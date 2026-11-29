<?php

declare(strict_types=1);

namespace AIForge\Demo;

/**
 * Answers Search Console analytics queries with invented data, site-wide.
 *
 * A site option, not the per-user dev mode: the sync runs from cron with no
 * user. Only `searchAnalytics.query` is faked; the property list and the OAuth
 * token stay real, so the whole plugin path runs as in production.
 */
final class FakeSearchConsole
{
    public const OPTION = 'aiforge_dev_fake_search_console';

    private const QUERY_URL = '#^https://www\.googleapis\.com/webmasters/v3/sites/[^/?]+/searchAnalytics/query$#';
    private const MAX_PAGES = 500;

    public static function register(): void
    {
        add_filter('pre_http_request', [self::class, 'intercept'], 10, 3);
    }

    public static function isEnabled(): bool
    {
        return get_option(self::OPTION) === '1';
    }

    public static function setEnabled(bool $enabled): void
    {
        if ($enabled) {
            update_option(self::OPTION, '1', false);
        } else {
            delete_option(self::OPTION);
        }
    }

    /**
     * @param false|array<mixed>|\WP_Error $pre
     * @param array<mixed>                 $args
     * @return false|array<mixed>|\WP_Error
     */
    public static function intercept($pre, $args, $url)
    {
        if ($pre !== false || !\is_string($url) || !preg_match(self::QUERY_URL, $url) || !self::isEnabled()) {
            return $pre;
        }

        $body = json_decode(\is_string($args['body'] ?? null) ? $args['body'] : '', true);
        $data = new FakeSearchConsoleData(self::pages(), self::unmatchedUrls(), wp_date('Y-m-d'));

        return [
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'body' => (string) wp_json_encode($data->respond(\is_array($body) ? $body : [])),
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /**
     * @return list<array{id: int, url: string, title: string}>
     */
    private static function pages(): array
    {
        $ids = get_posts([
            'post_type' => ['post', 'page'],
            'post_status' => 'publish',
            'numberposts' => self::MAX_PAGES,
            'orderby' => 'ID',
            'order' => 'ASC',
            'fields' => 'ids',
        ]);

        $pages = [];
        foreach ($ids as $id) {
            $url = get_permalink((int) $id);
            if (\is_string($url) && $url !== '') {
                $pages[] = [
                    'id' => (int) $id,
                    'url' => $url,
                    'title' => html_entity_decode(get_the_title((int) $id), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                ];
            }
        }

        return $pages;
    }

    /**
     * URLs a domain property reports that map to no post: the home page, an
     * archive, a search, and the same domain's main site.
     *
     * @return list<string>
     */
    private static function unmatchedUrls(): array
    {
        $home = home_url('/');
        $host = (string) wp_parse_url($home, PHP_URL_HOST);
        $parent = preg_replace('/^[^.]+\./', '', $host);

        $urls = [$home, home_url('/category/non-classe/'), home_url('/?s=cafe')];
        if (\is_string($parent) && $parent !== '' && $parent !== $host && str_contains($parent, '.')) {
            $urls[] = 'https://' . $parent . '/';
        }

        return $urls;
    }
}
