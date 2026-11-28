<?php

namespace Ptatap\Features;

defined('ABSPATH') || exit;

final class PluginActionLinks
{
    public function __construct()
    {
        add_filter('plugin_action_links_' . plugin_basename(PTATAP_PLUGIN_FILE), [$this, 'addActionLinks']);
    }

    public function addActionLinks(array $links): array
    {
        array_unshift(
            $links,
            '<a href="options-permalink.php">' .
            esc_html__('Permalinks Settings', 'post-type-archive-pages-and-permalink-settings') . '</a>'
        );
        array_unshift(
            $links,
            '<a href="options-reading.php">' .
            esc_html__('Reading Settings', 'post-type-archive-pages-and-permalink-settings') . '</a>'
        );
        return $links;
    }
}
