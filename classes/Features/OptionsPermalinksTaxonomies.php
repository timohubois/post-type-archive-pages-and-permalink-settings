<?php

namespace Ptatap\Features;

defined('ABSPATH') || exit;

use Ptatap\Features\SupportedTaxonomies;

final class OptionsPermalinksTaxonomies
{
    public const OPTION_NAME = 'ptatap_taxonomy_permalink';

    private static ?\Ptatap\Features\OptionsPermalinksTaxonomies $instance = null;

    private $options = false;

    public function __construct()
    {
        $this->options = get_option(self::OPTION_NAME);

        add_action('load-options-permalink.php', [$this, 'addSettings']);
    }

    public static function getInstance(): OptionsPermalinksTaxonomies
    {
        if (!self::$instance instanceof \Ptatap\Features\OptionsPermalinksTaxonomies) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function getOptions(): array|bool
    {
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
        $supportedTaxonomies = SupportedTaxonomies::getInstance()->getTaxonomies();

        if (empty($supportedTaxonomies)) {
            return;
        }

        // Register the sanitizer before processing this screen's custom save request.
        register_setting(
            'permalink',
            self::OPTION_NAME,
            [
                'type' => 'array',
                'sanitize_callback' => [self::class, 'sanitizeOptions'],
                'default' => [],
            ]
        );

        if (isset($_POST[self::OPTION_NAME])) {
            if (!current_user_can('manage_options')) {
                return;
            }

            if (!isset($_POST['optionsPermalinksTaxonomies_nonce'])) {
                return;
            }

            $nonce = sanitize_text_field(wp_unslash($_POST['optionsPermalinksTaxonomies_nonce']));
            if (!wp_verify_nonce($nonce, 'optionsPermalinksTaxonomies_update_option')) {
                return;
            }

            $optionValue = sanitize_option(
                self::OPTION_NAME,
                wp_unslash($_POST[self::OPTION_NAME])
            );

            update_option(self::OPTION_NAME, $optionValue);
        }

        add_settings_field(
            self::OPTION_NAME,
            __('Custom Taxonomies', 'post-type-archive-pages-and-permalink-settings'),
            [$this, 'renderOptionsSettingsField'],
            'permalink',
            'optional'
        );
    }

    public static function sanitizeOptions(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $sanitized = [];
        foreach ($value as $taxonomy => $slug) {
            if (!is_scalar($slug)) {
                continue;
            }

            $slug = sanitize_text_field((string) $slug);
            $sanitized[sanitize_key((string) $taxonomy)] = trim($slug, ' /');
        }

        return $sanitized;
    }

    public function renderOptionsSettingsField(): void
    {
        $supportedTaxonomies = SupportedTaxonomies::getInstance()->getTaxonomies();

        if (empty($supportedTaxonomies)) {
            return;
        }

        usort($supportedTaxonomies, function ($a, $b): int {
            return strcmp($a->name, $b->name);
        });

        $optionName = self::OPTION_NAME;

        wp_nonce_field('optionsPermalinksTaxonomies_update_option', 'optionsPermalinksTaxonomies_nonce');
        ?>
        <p class="description">
            <strong>
                <?php
                esc_html_e(
                    'Notice: Tags are not tested nor supported!',
                    'post-type-archive-pages-and-permalink-settings'
                );
                ?>
            </strong>
        </p>
        <br>
        <fieldset>
            <?php foreach ($supportedTaxonomies as $taxonomy) {
                $name = sprintf('%s[%s]', $optionName, $taxonomy->name);
                $value = is_array($this->options) && isset($this->options[$taxonomy->name])
                    ? $this->options[$taxonomy->name]
                    : '';
                $placeholder = $taxonomy->rewrite['slug'] ?? $taxonomy->name;
                ?>
                <label for="<?php echo esc_attr($optionName) ?>">
                    <strong>
                        <?php echo esc_html($taxonomy->label); ?>
                        <?php esc_html_e('base', 'post-type-archive-pages-and-permalink-settings') ?>
                    </strong><br>
                    <code><?php echo esc_url(home_url()) . '/'; ?></code>
                    <input
                        type="text"
                        name="<?php echo esc_attr($name) ?>"
                        value="<?php echo esc_attr($value) ?>"
                        placeholder="<?php echo esc_attr($placeholder) ?>"
                    />
                    <code><?php echo esc_html(user_trailingslashit('/%taxonomyname%', 'category')); ?></code>
                </label><br>
            <?php }
            ?>
        </fieldset>
        <?php
    }
}
