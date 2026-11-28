<?php

namespace RewriteBasesI18n\Features;

defined('ABSPATH') || exit;

class RewriteBaseLocalizer
{
    private const OPTION_PREFIX = 'rewrite-bases-internationalization_rewrite_bases_';
    private const RUNTIME_SCHEMA_VERSION = '1';
    private const RUNTIME_BASES_FINGERPRINT_OPTION = 'rewrite-bases-internationalization_runtime_bases_fingerprint';
    private const NONCE_ACTION = 'rewrite-bases-internationalization_update_option';
    private const NONCE_NAME = 'rewrite-bases-internationalization_nonce';

    /**
     * Map persistent option keys to WordPress rewrite properties.
     *
     * @var array $bases Array of rewrite bases.
     */
    private array $bases = [
        'author' => 'author_base',
        'search' => 'search_base',
        'comments' => 'comments_base',
        'comment-page' => 'comments_pagination_base',
        'page' => 'pagination_base'
    ];

    /**
     * Default metadata calculated once per site locale in this request.
     *
     * @var array
     */
    private array $defaults = [];

    private static ?self $instance = null;

    /**
     * Constructor: Set up WordPress hooks.
     */
    public function __construct()
    {
        add_action('init', [$this, 'updateRewriteBases']);
        add_action('load-options-permalink.php', [$this, 'registerSettings']);
    }

    /**
     * Initialize the class.
     */
    public static function init(): void
    {
        self::getInstance();
    }

    /**
     * Get the instance of the class.
     *
     * @return self The instance of the class.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Update rewrite bases with custom or default values.
     */
    public function updateRewriteBases(): void
    {
        global $wp_rewrite;

        $effectiveBases = [];
        foreach ($this->bases as $key => $base) {
            $custom = $this->deriveRuntimeBase($this->getOption($key));
            $effectiveBases[$key] = $custom ?: $this->getDefaultValue($key)['value'];
            $wp_rewrite->{$base} = $effectiveBases[$key];
        }

        // Recompute Core's cached structures from the current bases.
        unset($wp_rewrite->author_structure, $wp_rewrite->search_structure, $wp_rewrite->comment_feed_structure);

        $fingerprint = hash('sha256', self::RUNTIME_SCHEMA_VERSION . ':' . wp_json_encode($effectiveBases));
        if (get_option(self::RUNTIME_BASES_FINGERPRINT_OPTION) !== $fingerprint && $this->invalidateRewriteRules()) {
            update_option(self::RUNTIME_BASES_FINGERPRINT_OPTION, $fingerprint);
        }
    }

    /**
     * Confirm stale rewrite rules were removed or did not exist.
     */
    private function invalidateRewriteRules(): bool
    {
        global $wpdb;

        if (delete_option('rewrite_rules')) {
            return true;
        }

        // Core can cache the option as missing even when the database delete fails.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the database, not the option cache.
        $optionId = $wpdb->get_var(
            $wpdb->prepare("SELECT option_id FROM $wpdb->options WHERE option_name = %s", 'rewrite_rules')
        );

        return $optionId === null && $wpdb->last_error === '';
    }

    /**
     * Register settings and add settings fields.
     */
    public function registerSettings(): void
    {
        $this->handlePostRequests();

        add_settings_section(
            self::OPTION_PREFIX . 'rewrite_bases',
            __('Rewrite Bases', 'rewrite-bases-internationalization'),
            [$this, 'renderSectionDescription'],
            'permalink'
        );

        foreach ($this->bases as $key => $base) {
            $this->registerSettingField($key);
        }
    }

    /**
     * Handle POST requests for updating options.
     */
    private function handlePostRequests(): void
    {
        // Verify the nonce before processing rewrite-base options.
        if (!array_key_exists(self::NONCE_NAME, $_POST)) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The value is type-checked and verified below.
        $nonceValue = wp_unslash($_POST[self::NONCE_NAME]);
        if (!is_string($nonceValue)) {
            return;
        }

        $nonce = sanitize_text_field($nonceValue);
        if (!wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return;
        }

        $submittedValues = [];
        foreach ($this->bases as $key => $base) {
            $optionName = self::OPTION_PREFIX . $key . '_base';
            if (!array_key_exists($optionName, $_POST)) {
                continue;
            }

            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The value is type-checked and sanitized below.
            $postedValue = wp_unslash($_POST[$optionName]);
            if (!is_string($postedValue)) {
                $this->addInvalidSettingsError();
                return;
            }

            if ($this->isBlankInput($postedValue)) {
                $submittedValues[$optionName] = null;
                continue;
            }

            $inputValue = sanitize_title($postedValue);
            if ($inputValue === '0') {
                // Published versions treated this slug as an empty base.
                $submittedValues[$optionName] = null;
                continue;
            }

            if (
                !is_string($inputValue)
                || $inputValue === ''
                || $this->deriveRuntimeBase($inputValue) === false
            ) {
                $this->addInvalidSettingsError();
                return;
            }

            $submittedValues[$optionName] = $inputValue;
        }

        foreach ($submittedValues as $optionName => $inputValue) {
            if ($inputValue === null) {
                delete_option($optionName);
                continue;
            }

            update_option($optionName, $inputValue);
        }

        // Apply saved values before WordPress rebuilds the permalink rules.
        $this->updateRewriteBases();
    }

    /**
     * Add a settings error for malformed rewrite-base values.
     */
    private function addInvalidSettingsError(): void
    {
        add_settings_error(
            self::OPTION_PREFIX . 'rewrite_bases',
            self::OPTION_PREFIX . 'invalid_value',
            __(
                'Rewrite base settings were not saved because one or more values are invalid.',
                'rewrite-bases-internationalization'
            )
        );
    }

    /**
     * Determine whether a submitted value contains only whitespace.
     *
     * @param string $value Submitted value.
     * @return bool Whether the value is blank.
     */
    private function isBlankInput(string $value): bool
    {
        return $value === '' || preg_match('/\A\s*\z/u', $value) === 1;
    }

    /**
     * Decode and validate a stored rewrite base for use by WP_Rewrite.
     *
     * @param mixed $candidate Stored rewrite base candidate.
     * @return string|false Decoded runtime base, or false when invalid.
     */
    private function deriveRuntimeBase(mixed $candidate): string|false
    {
        if (!is_string($candidate) || $candidate === '' || strlen($candidate) > 200) {
            return false;
        }

        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $candidate) === 1) {
            return false;
        }

        $decoded = rawurldecode($candidate);
        if (
            $decoded === ''
            || $decoded === '0'
            || preg_match('//u', $decoded) !== 1
            || str_contains($decoded, '%')
            || preg_match('/[\p{C}\p{Z}]/u', $decoded) === 1
            || preg_match('/[\x00-\x2C\x2E-\x2F\x3A-\x40\x5B-\x5E\x60\x7B-\x7F]/', $decoded) === 1
        ) {
            return false;
        }

        return $decoded;
    }

    /**
     * Register a setting field for a specific rewrite base.
     *
     * @param string $key The key for the rewrite base.
     */
    private function registerSettingField(string $key): void
    {
        $optionName = self::OPTION_PREFIX . $key . '_base';
        $label = $this->getFieldLabel($key);

        register_setting(
            'permalink',
            $optionName,
            ['type' => 'string', 'sanitize_callback' => 'sanitize_title']
        );

        add_settings_field(
            $optionName,
            $label,
            [$this, 'renderSettingField'],
            'permalink',
            self::OPTION_PREFIX . 'rewrite_bases',
            ['label_for' => $optionName, 'key' => $key]
        );
    }

    /**
     * Render the description for the settings section.
     */
    public function renderSectionDescription(): void
    {
        wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME, false);

        echo '<p>';
        esc_html_e(
            'Enter custom rewrite bases for author, search, comments and pagination.',
            'rewrite-bases-internationalization'
        );
        echo ' ';
        esc_html_e(
            'Blank inputs use translated WordPress labels; comment pagination keeps the native comment-page base.',
            'rewrite-bases-internationalization'
        );
        echo '</p>';
    }

    /**
     * Render an individual setting field.
     *
     * @param array $args Arguments passed to the callback.
     */
    public function renderSettingField(array $args): void
    {
        global $wp_rewrite;

        $optionName = $args['label_for'];
        $key = $args['key'];
        $value = $this->getOption($key);
        $default = $this->getDefaultValue($key);
        $invalidCustom = !in_array($value, [false, '', '0'], true) && $this->deriveRuntimeBase($value) === false;
        $descriptionId = $optionName . '-description';
        $warningId = $optionName . '-warning';

        $prefix = home_url('/' . $wp_rewrite->root);
        if ($key === 'author') {
            $prefix = home_url($wp_rewrite->front);
        } elseif ($key === 'comment-page') {
            $prefix = home_url('%postname%/');
        }
        echo '<code>' . esc_url($prefix) . '</code>';

        echo '<input type="text" id="' . esc_attr($optionName)
            . '" name="' . esc_attr($optionName)
            . '" value="' . esc_attr(is_string($value) ? $value : '')
            . '" placeholder="' . esc_attr($default['value']) . '"';
        if ($invalidCustom) {
            echo ' aria-invalid="true" aria-describedby="' . esc_attr($descriptionId . ' ' . $warningId) . '"';
        } else {
            echo ' aria-describedby="' . esc_attr($descriptionId) . '"';
        }
        echo '>';

        if ($key === 'page') {
            echo '<code>/2/</code>';
        } elseif ($key === 'comment-page') {
            echo '<code>-2/</code>';
        } elseif ($key === 'author') {
            echo '<code>/%authorname%/</code>';
        } elseif ($key === 'comments') {
            echo '<code>/' . esc_html($wp_rewrite->feed_base) . '/</code>';
        } else {
            echo '<code>/</code>';
        }

        echo '<p id="' . esc_attr($descriptionId) . '" class="description">';
        /* translators: 1: WordPress Core default value, 2: Internationalized value,
         * 3: Internationalized value (translation), 4: Original value, 5: Translation source
         */
        $descriptionFormat = __(
            'WordPress Core default value: %1$s | Internationalized %2$s: %3$s (Translation of: %4$s, Source: %5$s)',
            'rewrite-bases-internationalization'
        );
        printf(
            esc_html($descriptionFormat),
            '<code>' . esc_html($default['native']) . '</code>',
            esc_html($default['locale']),
            '<code>' . esc_html($default['value']) . '</code>',
            '<code>' . esc_html($default['original']) . '</code>',
            '<strong>' . esc_html($default['source']) . '</strong>',
        );
        echo '</p>';

        if ($invalidCustom) {
            echo '<div class="notice notice-warning inline"><p id="' . esc_attr($warningId) . '">';
            printf(
                /* translators: 1: Rewrite base field label, 2: Effective fallback value. */
                esc_html__(
                    'The stored value for %1$s is invalid. The effective fallback is "%2$s".',
                    'rewrite-bases-internationalization'
                ),
                esc_html($this->getFieldLabel($key)),
                esc_html($default['value'])
            );
            echo '</p></div>';
        }
    }

    /**
     * Get the stored base without assuming legacy values have the correct type.
     *
     * @param string $key Rewrite base key.
     * @return mixed Stored option value, or false if it is not set.
     */
    private function getOption(string $key): mixed
    {
        return get_option(self::OPTION_PREFIX . $key . '_base');
    }

    /**
     * Get the localized field label.
     *
     * @param string $key Rewrite base key.
     * @return string Localized field label.
     */
    private function getFieldLabel(string $key): string
    {
        $labels = [
            'author' => __('Author Base', 'rewrite-bases-internationalization'),
            'search' => __('Search Base', 'rewrite-bases-internationalization'),
            'comments' => __('Comments Base', 'rewrite-bases-internationalization'),
            'comment-page' => __('Comment Page Base', 'rewrite-bases-internationalization'),
            'page' => __('Page Base', 'rewrite-bases-internationalization')
        ];

        return $labels[$key];
    }

    public function deleteOptions(): void
    {
        foreach ($this->bases as $key => $base) {
            delete_option(self::OPTION_PREFIX . $key . '_base');
        }

        delete_option(self::RUNTIME_BASES_FINGERPRINT_OPTION);
    }

    /**
     * Get the default value for a specific key.
     *
     * @param string $key The key for the default value.
     * @return array An array containing default value information.
     */
    private function getDefaultValue(string $key): array
    {
        $siteLocale = get_option('WPLANG', get_locale()) ?: 'en_US';
        if (isset($this->defaults[$siteLocale])) {
            return $this->defaults[$siteLocale][$key];
        }

        $switchedLocale = switch_to_locale($siteLocale);
        if (!$switchedLocale && determine_locale() !== $siteLocale) {
            // Match Core's English fallback when the site's language pack is unavailable.
            $switchedLocale = switch_to_locale('en_US');
        }

        try {
            $labels = [
                'author' => __('Author', 'default'),
                'search' => __('Search', 'default'),
                'comments' => __('Comments', 'default'),
                'comment-page' => 'comment-page',
                'page' => _x('Page', 'post type singular name', 'default')
            ];

            $defaults = [];
            foreach ($labels as $baseKey => $translated) {
                $candidate = $baseKey === 'comment-page' ? $translated : sanitize_title($translated);
                $runtime = $this->deriveRuntimeBase($candidate);
                $defaults[$baseKey] = [
                    'value' => $runtime === false ? $baseKey : $runtime,
                    'original' => $translated,
                    'native' => $baseKey,
                    'source' => 'WordPress Core',
                    'locale' => $siteLocale
                ];
            }
            $this->defaults[$siteLocale] = $defaults;
        } finally {
            if ($switchedLocale) {
                restore_previous_locale();
            }
        }

        return $this->defaults[$siteLocale][$key];
    }
}
