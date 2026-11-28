<?php

namespace Ptatap\Compatibility;

use Ptatap\Features\FlushRewriteRules;
use Ptatap\Features\OptionsPermalinksPostTypes;
use Ptatap\Features\OptionsPermalinksTaxonomies;
use Ptatap\Features\OptionsReadingPostTypes;
use Ptatap\Features\SupportedPostTypes;
use WP_Admin_Bar;
use WP_Post;

defined('ABSPATH') || exit;

final class WordPress
{
    private array $taxonomyRewriteRules = [];

    public function __construct()
    {
        $this->trackTaxonomyRewriteRules();
        add_filter('rewrite_rules_array', [$this, 'updateTaxonomyRewriteRulesOrder'], PHP_INT_MAX);
        add_action('template_redirect', [$this, 'handle404']);

        add_filter('wp_title', [$this, 'updateTitle']);
        add_filter('get_the_archive_title', [$this, 'updateTitle']);

        add_filter('wp_nav_menu_objects', [$this, 'updateNavMenuObjects'], 10, 1);

        add_action('admin_bar_menu', [$this, 'addAdminBarEditLink'], 80);
        add_action('display_post_states', [$this, 'addPostStateLabel'], 10, 2);
        add_action('post_updated', [$this, 'postUpdated'], 10, 3);
    }

    private function trackTaxonomyRewriteRules(): void
    {
        $options = OptionsPermalinksTaxonomies::getInstance()->getOptions() ?: [];

        foreach ($options as $taxonomy => $slug) {
            if (!$slug) {
                continue;
            }

            add_filter($taxonomy . '_rewrite_rules', function (array $rules) use ($taxonomy): array {
                $this->taxonomyRewriteRules[$taxonomy] = $rules;
                return $rules;
            }, PHP_INT_MAX);
        }
    }

    public function updateTaxonomyRewriteRulesOrder(array $rules): array
    {
        $options = OptionsPermalinksTaxonomies::getInstance()->getOptions() ?: [];

        foreach (array_keys($options) as $taxonomy) {
            $taxonomyRules = $this->taxonomyRewriteRules[$taxonomy] ?? [];
            if ($taxonomyRules === []) {
                continue;
            }

            $matchingRules = array_intersect_assoc($rules, $taxonomyRules);
            $rules = $matchingRules + array_diff_key($rules, $matchingRules);
        }

        $this->taxonomyRewriteRules = [];
        return $rules;
    }

    public function handle404(): void
    {
        if (!is_404()) {
            return;
        }

        $optionsPermalinksPostTypes = OptionsPermalinksPostTypes::getInstance()->getOptions();
        if ($optionsPermalinksPostTypes === false || $optionsPermalinksPostTypes === []) {
            return;
        }

        $optionsReadingPostTypes = OptionsReadingPostTypes::getInstance()->getOptions();
        if ($optionsReadingPostTypes === false || $optionsReadingPostTypes === []) {
            return;
        }

        global $wp;
        $requestPath = self::normalizeRequestPath(is_string($wp->request ?? null) ? $wp->request : '');

        foreach ($optionsPermalinksPostTypes as $postType => $postTypeSlug) {
            $postTypeArchivePageId = $optionsReadingPostTypes[$postType] ?? null;
            if (!$postTypeArchivePageId || !$postTypeSlug) {
                continue;
            }

            $postTypeObject = get_post_type_object($postType);
            if (!$postTypeObject || !is_array($postTypeObject->rewrite)) {
                continue;
            }

            $routes = self::getPostTypeRoutes($postTypeObject, (string) $postTypeSlug);
            $postTypeArchivePageUri = get_page_uri($postTypeArchivePageId);
            if (is_string($postTypeArchivePageUri) && $postTypeArchivePageUri !== '') {
                $routes = array_merge($routes, self::getPostTypeRoutes($postTypeObject, $postTypeArchivePageUri));
            }

            if (!in_array($requestPath, $routes, true)) {
                continue;
            }

            $archiveUrl = get_post_type_archive_link($postType);
            if (!is_string($archiveUrl) || $archiveUrl === '') {
                continue;
            }

            if (in_array($requestPath, self::getUrlRequestPaths($archiveUrl), true)) {
                continue;
            }

            wp_safe_redirect($archiveUrl, 301);
            exit;
        }
    }

    private static function getPostTypeRoutes(object $postType, string $base): array
    {
        global $wp_rewrite;

        $useFront = $postType->rewrite['with_front'] ?? false;
        $prefix = ltrim($useFront ? $wp_rewrite->front : $wp_rewrite->root, '/');
        return self::getRequestPathVariants($prefix . $base);
    }

    private static function getUrlRequestPaths(string $url): array
    {
        $path = wp_parse_url($url, PHP_URL_PATH);
        $homePath = wp_parse_url(home_url('/'), PHP_URL_PATH);
        if (!is_string($path)) {
            return [];
        }

        $path = self::normalizeRequestPath($path);
        $homePath = is_string($homePath) ? self::normalizeRequestPath($homePath) : '';
        if ($homePath !== '' && ($path === $homePath || str_starts_with($path, $homePath . '/'))) {
            $path = ltrim(substr($path, strlen($homePath)), '/');
        }

        return self::getRequestPathVariants($path);
    }

    private static function getRequestPathVariants(string $path): array
    {
        global $wp_rewrite;

        $path = self::normalizeRequestPath($path);
        $variants = [$path];
        $index = trim($wp_rewrite->index, '/');
        if ($index !== '' && ($path === $index || str_starts_with($path, $index . '/'))) {
            $variants[] = ltrim(substr($path, strlen($index)), '/');
        }

        return array_values(array_unique($variants));
    }

    private static function normalizeRequestPath(string $path): string
    {
        return trim(rawurldecode($path), '/');
    }

    public static function updateTitle(string $title): string
    {
        if (is_search()) {
            return $title;
        }

        // If we have a post_type query parameter, it's a taxonomy page filtered by post type
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only title selection.
        if (is_tax() && isset($_GET['post_type'])) {
            return self::updateTaxonomyTitle($title);
        }

        // If we have a taxonomy query parameter, it's a post type archive filtered by taxonomy
        if (is_post_type_archive() && self::hasTaxonomyFilter()) {
            return self::updateCustomArchiveTitle($title);
        }

        // Standard taxonomy pages (without post_type filter)
        if (is_tax()) {
            return self::updateTaxonomyTitle($title);
        }

        // Standard post type archives (without taxonomy filter)
        if (is_post_type_archive() || (is_archive() && !is_tax())) {
            return self::updateCustomArchiveTitle($title);
        }

        return $title;
    }

    /**
     * Check if there's a taxonomy filter in the query parameters
     */
    private static function hasTaxonomyFilter(): bool
    {
        $taxonomyOptions = OptionsPermalinksTaxonomies::getInstance()->getOptions() ?: [];

        foreach (array_keys($taxonomyOptions) as $taxonomy) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only title selection.
            if (isset($_GET[$taxonomy])) {
                return true;
            }
        }

        return false;
    }

    private static function updateCustomArchiveTitle(string $title): string
    {
        $postType = get_query_var('post_type') ?: 'post';
        $queriedObject = get_post_type_object($postType);
        $postType = $queriedObject->name ?? null;
        $options = OptionsReadingPostTypes::getInstance()->getOptions() ?: [];
        $postTypeArchivePageId = $options[$postType ?? ''] ?? null;

        if ($postTypeArchivePageId) {
            $archivePage = get_post($postTypeArchivePageId);
            if ($archivePage instanceof WP_Post) {
                return esc_html($archivePage->post_title);
            }
        }

        return $title;
    }

    private static function updateTaxonomyTitle(string $title): string
    {
        $queriedObject = get_queried_object();

        // Ensure we have a valid taxonomy object
        if (!$queriedObject || !isset($queriedObject->taxonomy) || !isset($queriedObject->name)) {
            return $title;
        }

        $taxonomy = $queriedObject->taxonomy;
        $taxonomyPermalinkOption = OptionsPermalinksTaxonomies::getInstance()->getOptions()[$taxonomy] ?? null;

        if ($taxonomyPermalinkOption) {
            return esc_html($queriedObject->name);
        }

        return $title;
    }

    public function updateNavMenuObjects(array $sortedMenuItems): array
    {
        global $wp_query;

        $queriedObject = get_queried_object();

        if (!$queriedObject) {
            return $sortedMenuItems;
        }

        $queriedPostType = false;
        $queriedTaxonomy = false;

        if (is_singular()) {
            $queriedPostType = $queriedObject->post_type;
        }

        if (is_post_type_archive()) {
            $queriedPostType = $queriedObject->name;
        }

        if (is_archive() && is_string($wp_query->get('post_type'))) {
            $queryPostType  = $wp_query->get('post_type');
            $queriedPostType = $queryPostType ?: 'post';
        }

        if (is_tax()) {
            $queriedTaxonomy = $queriedObject->taxonomy;
            $optionsPermalinksTaxonomies = OptionsPermalinksTaxonomies::getInstance()->getOptions() ?: [];
            if (array_key_exists($queriedTaxonomy, $optionsPermalinksTaxonomies)) {
                $queriedTaxonomy = $queriedObject->taxonomy;
            }
        }

        if (!$queriedPostType) {
            return $sortedMenuItems;
        }

        $postTypeArchivePageId = OptionsReadingPostTypes::getInstance()->getOptions()[$queriedPostType] ?? null;

        if (!$postTypeArchivePageId) {
            return $sortedMenuItems;
        }

        foreach ($sortedMenuItems as &$sortedMenuItem) {
            if (
                $sortedMenuItem->type === 'post_type' &&
                $sortedMenuItem->object === 'page' &&
                (int) $sortedMenuItem->object_id === (int) $postTypeArchivePageId
            ) {
                if (is_singular($queriedPostType) || is_tax($queriedTaxonomy)) {
                    $sortedMenuItem->classes[] = 'current-menu-item-ancestor';
                    $sortedMenuItem->current_item_ancestor = true;
                    $sortedMenuItems = $this->recursiveAddAncestor($sortedMenuItem, $sortedMenuItems);
                }

                if (is_post_type_archive($queriedPostType)) {
                    $sortedMenuItem->classes[] = 'current-menu-item';
                    $sortedMenuItem->current = true;
                    $sortedMenuItems = $this->recursiveAddAncestor($sortedMenuItem, $sortedMenuItems);
                }

                if (is_archive() && $queriedPostType === $wp_query->get('post_type')) {
                    $sortedMenuItems = $this->recursiveAddAncestor($sortedMenuItem, $sortedMenuItems);
                }
            }
        }

        return $sortedMenuItems;
    }

    private function recursiveAddAncestor($child, $items): array
    {

        if ((int) $child->menu_item_parent === 0) {
            return $items;
        }

        foreach ($items as $item) {
            if ((int) $item->ID === (int) $child->menu_item_parent) {
                $item->classes[] = 'current-menu-item-ancestor';
                $item->current_item_ancestor = true;
                if ((int) $item->menu_item_parent !== 0) {
                    $items = $this->recursiveAddAncestor($item, $items);
                }

                break;
            }
        }

        return $items;
    }

    public static function addAdminBarEditLink(WP_Admin_Bar $wpAdminBar): void
    {
        if ((is_admin() || !is_admin_bar_showing()) && !is_archive() && !is_404()) {
            return;
        }

        $queriedObject = get_queried_object();
        $postType = $queriedObject->name ?? null;
        $postTypeArchivePageId = OptionsReadingPostTypes::getInstance()->getOptions()[$postType] ?? null;
        if ($postTypeArchivePageId) {
            $editPostLink = get_edit_post_link($postTypeArchivePageId);
            $wpAdminBar->add_menu(
                [
                    'id' => 'edit',
                    // WordPress 7.2+ needs an explicit icon; older versions ignore it
                    // and retain core's CSS pencil.
                    'icon' => 'core-admin/pencil',
                    'title' => sprintf(
                        '%1$s %2$s',
                        __('Edit', 'post-type-archive-pages-and-permalink-settings'),
                        self::getArchivePagePostTypeName($postTypeArchivePageId)
                    ),
                    'href' => $editPostLink,
                    'parent' => false,
                ]
            );
        }
    }

    public function addPostStateLabel(array $postStates, WP_Post $wpPost): array
    {
        $optionsReadingPostTypes = OptionsReadingPostTypes::getInstance()->getOptions();

        if ($optionsReadingPostTypes === [] || $optionsReadingPostTypes === false) {
            return $postStates;
        }

        foreach ($optionsReadingPostTypes as $postType => $postTypeArchivePageId) {
            $supportedPostTypes = SupportedPostTypes::getInstance()->getPostTypes();
            $postTypeLabel = $supportedPostTypes[$postType]->labels->archives ??
                $supportedPostTypes[$postType]->labels->name ?? null;
            if ((int)$postTypeArchivePageId === 0) {
                continue;
            }

            if ((int)$wpPost->ID !== (int)$postTypeArchivePageId) {
                continue;
            }

            $postStates[] = sprintf(
                '%1$s',
                $postTypeLabel
            );
        }

        return $postStates;
    }

    public function postUpdated(int $postId, WP_Post $postAfter, WP_Post $postBefore): void
    {

        if ($postAfter->post_type !== 'page') {
            return;
        }

        if (
            $postAfter->post_name === $postBefore->post_name &&
            $postAfter->post_status === $postBefore->post_status &&
            $postAfter->post_parent === $postBefore->post_parent
        ) {
            return;
        }

        $optionsReadingPostTypes = OptionsReadingPostTypes::getInstance()->getOptions();
        if ($optionsReadingPostTypes === [] || $optionsReadingPostTypes === false) {
            return;
        }

        foreach ($optionsReadingPostTypes as $optionReadingPostType) {
            $archivePageId = (int) $optionReadingPostType;
            if ($archivePageId <= 0) {
                continue;
            }

            if (
                $archivePageId === $postId ||
                in_array($postId, get_post_ancestors($archivePageId), true)
            ) {
                FlushRewriteRules::getInstance()->setup();
                return;
            }
        }
    }

    private static function getArchivePagePostTypeName($postTypeArchivePageId): string
    {
        $isPage = (get_post_field('post_type', $postTypeArchivePageId) === 'page');
        if ($isPage) {
            return __('Page', 'post-type-archive-pages-and-permalink-settings');
        }

        $archivePagePostType = get_post_type($postTypeArchivePageId);
        if (!is_object($archivePagePostType)) {
            return '';
        }

        if (!isset($archivePagePostType->labels->name)) {
            return '';
        }

        return $archivePagePostType->labels->name;
    }
}
