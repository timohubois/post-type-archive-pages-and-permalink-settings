<?php

namespace Ptatap\Features;

defined('ABSPATH') || exit;

use Ptatap\Features\FlushRewriteRules;
use Ptatap\Features\SupportedPostTypes;

final class OptionsReadingPostTypes
{
    public const OPTION_NAME = 'ptatap_post_type_reading_settings';

    private static ?\Ptatap\Features\OptionsReadingPostTypes $instance = null;

    private $options = false;

    public function __construct()
    {
        $this->options = get_option(self::OPTION_NAME);

        add_action('admin_init', [$this, 'addSettings']);
        add_action('add_option_' . self::OPTION_NAME, [FlushRewriteRules::getInstance(), 'setup'], 10, 0);
        add_action('update_option_' . self::OPTION_NAME, [$this, 'maybeFlushRewriteRules'], 10, 3);
    }

    public static function getInstance(): OptionsReadingPostTypes
    {
        if (!self::$instance instanceof \Ptatap\Features\OptionsReadingPostTypes) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function getOptions(): array|bool
    {
        $this->options = apply_filters('ptatap_post_type_reading_settings', $this->options);

        if ($this->isOptionsEmpty($this->options)) {
            return false;
        }

        return $this->options;
    }

    private function isOptionsEmpty(array|bool $options): bool
    {
        if (is_bool($options)) {
            return $options;
        }

        foreach ($options as $value) {
            if (!empty($value)) {
                return false;
            }
        }

        return true;
    }

    public static function deleteOptions(): void
    {
        delete_option(self::OPTION_NAME);
    }

    public function addSettings(): void
    {
        $supportedPostTypes = SupportedPostTypes::getInstance()->getPostTypes();

        if (empty($supportedPostTypes)) {
            return;
        }

        $optionName = self::OPTION_NAME;

        add_settings_field(
            $optionName,
            __('Archive Pages', 'post-type-archive-pages-and-permalink-settings'),
            [$this, 'renderSettings'],
            'reading'
        );

        register_setting(
            'reading',
            $optionName,
            [
                'type' => 'array',
                'sanitize_callback' => [self::class, 'sanitizeOptions'],
                'default' => [],
            ]
        );
    }

    public static function sanitizeOptions(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $sanitized = [];
        foreach ($value as $postType => $pageId) {
            $postType = sanitize_key((string) $postType);
            if ($postType === '') {
                continue;
            }

            $sanitized[$postType] = '';
            if (
                $pageId === '' ||
                is_bool($pageId) ||
                (!is_int($pageId) && !is_string($pageId)) ||
                !preg_match('/^[1-9][0-9]*$/', (string) $pageId)
            ) {
                continue;
            }

            $pageId = (int) $pageId;
            $page = get_post($pageId);
            if ($page instanceof \WP_Post && $page->post_type === 'page') {
                $sanitized[$postType] = $pageId;
            }
        }

        return $sanitized;
    }

    public function renderSettings(): void
    {
        $supportedPostTypes = SupportedPostTypes::getInstance()->getPostTypes();

        if (empty($supportedPostTypes)) {
            return;
        }

        usort($supportedPostTypes, function ($a, $b): int {
            return strcmp($a->name, $b->name);
        });

        ?>
        <p class="description">
            <?php
            esc_html_e(
                'Select the page to display the archive for each post type.',
                'post-type-archive-pages-and-permalink-settings'
            );
            ?>
        </p>
        <br>
        <fieldset>
            <?php foreach ($supportedPostTypes as $postType) {
                $optionName = self::OPTION_NAME;
                $selected = is_array($this->options) && isset($this->options[$postType->name])
                    ? $this->options[$postType->name]
                    : null
                ?>
                <label for="<?php echo esc_attr($optionName) ?>">
                    <?php
                    printf(
                        '%1$s %2$s',
                        esc_html($postType->label),
                        esc_html__('page:', 'post-type-archive-pages-and-permalink-settings')
                    )
                    ?>
                    <?php
                    wp_dropdown_pages(
                        [
                            'name' => esc_attr(sprintf('%s[%s]', $optionName, $postType->name)),
                            'echo' => 1,
                            'show_option_none' => esc_attr__(
                                '&mdash; Select &mdash;',
                                'post-type-archive-pages-and-permalink-settings'
                            ),
                            'option_none_value' => '',
                            'selected' => esc_attr($selected)
                        ]
                    );
                    ?>
                </label><br>
            <?php }
            ?>
        </fieldset>
        <?php
    }

    public function maybeFlushRewriteRules(mixed $oldValue, mixed $value, string $option): void
    {
        // Stored option maps must match in keys, order and scalar value types.
        if ($oldValue === $value) {
            return;
        }

        FlushRewriteRules::getInstance()->setup();
    }
}
