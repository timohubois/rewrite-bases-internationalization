<?php

namespace RewriteBasesI18n\Features;

defined('ABSPATH') || exit;

class RewriteBaseLocalizer
{
    private const OPTION_PREFIX = 'rewrite-bases-internationalization_rewrite_bases_';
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

        foreach ($this->bases as $key => $base) {
            $wp_rewrite->{$base} = $this->getOption($key) ?: $this->getDefaultValue($key)['value'];
        }

        // Recompute Core's cached structures from the current bases.
        unset($wp_rewrite->author_structure, $wp_rewrite->search_structure, $wp_rewrite->comment_feed_structure);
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
        if (!current_user_can('manage_options')) {
            return;
        }

        // Verify the nonce before processing rewrite-base options.
        if (!isset($_POST[self::NONCE_NAME])) {
            return;
        }

        $nonce = sanitize_text_field(wp_unslash($_POST[self::NONCE_NAME]));
        if (!wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return;
        }

        foreach ($this->bases as $key => $base) {
            $optionName = self::OPTION_PREFIX . $key . '_base';
            if (isset($_POST[$optionName])) {
                $inputValue = sanitize_title(wp_unslash($_POST[$optionName]));

                if (empty($inputValue)) {
                    delete_option($optionName);
                    continue;
                }

                update_option($optionName, $inputValue);
            }
        }

        // Apply saved values before WordPress rebuilds the permalink rules.
        $this->updateRewriteBases();
    }

    /**
     * Register a setting field for a specific rewrite base.
     *
     * @param string $key The key for the rewrite base.
     */
    private function registerSettingField(string $key): void
    {
        $optionName = self::OPTION_PREFIX . $key . '_base';
        $label = ucfirst($key) . ' Base';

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

        $prefix = home_url('/' . $wp_rewrite->root);
        if ($key === 'author') {
            $prefix = home_url($wp_rewrite->front);
        } elseif ($key === 'comment-page') {
            $prefix = home_url('%postname%/');
        }
        echo '<code>' . esc_url($prefix) . '</code>';

        echo '<input type="text" id="' . esc_attr($optionName)
            . '" name="' . esc_attr($optionName)
            . '" value="' . esc_attr($value)
            . '" placeholder="' . esc_attr($default['value']) . '">';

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

        echo '<p class="description">';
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
    }

    /**
     * Get the option value for a specific key.
     *
     * @param string $key The key for the option.
     * @return string|bool The option value or false if not set.
     */
    private function getOption(string $key): string|bool
    {
        $optionName = self::OPTION_PREFIX . $key . '_base';
        return get_option($optionName);
    }

    public function deleteOptions(): void
    {
        foreach ($this->bases as $key => $base) {
            delete_option(self::OPTION_PREFIX . $key . '_base');
        }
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
                $defaults[$baseKey] = [
                    'value' => $baseKey === 'comment-page' ? $translated : sanitize_title($translated),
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
