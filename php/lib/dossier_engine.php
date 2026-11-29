<?php
/**
 * Dossier engine v2.
 *
 * Широкий поиск по публичным профилям и социальным платформам.
 * Используются только открытые страницы и официальные публичные API.
 * Результат — предварительные данные, а не установление личности.
 */
declare(strict_types=1);

if (!defined('DOSSIER_SCHEMA')) define('DOSSIER_SCHEMA', 'osint-dossier/2.0');

/* -------------------------------------------------------------------------
 * Базовые помощники (без обязательного mbstring)
 * ---------------------------------------------------------------------- */

function dossier_chars(string $text): array {
    if ($text === '') return [];
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($chars) ? $chars : str_split($text);
}

function dossier_length(string $text): int {
    if (function_exists('mb_strlen')) return mb_strlen($text, 'UTF-8');
    return count(dossier_chars($text));
}

function dossier_cut(string $text, int $limit): string {
    if ($limit <= 0) return '';
    if (function_exists('mb_substr')) {
        $value = mb_substr($text, 0, $limit, 'UTF-8');
        return dossier_length($text) > $limit ? $value . '…' : $value;
    }
    $chars = dossier_chars($text);
    $value = implode('', array_slice($chars, 0, $limit));
    return count($chars) > $limit ? $value . '…' : $value;
}

function dossier_lower(string $text): string {
    if (function_exists('mb_strtolower')) return mb_strtolower($text, 'UTF-8');
    $map = ['А'=>'а','Б'=>'б','В'=>'в','Г'=>'г','Д'=>'д','Е'=>'е','Ё'=>'ё','Ж'=>'ж','З'=>'з','И'=>'и','Й'=>'й','К'=>'к','Л'=>'л','М'=>'м','Н'=>'н','О'=>'о','П'=>'п','Р'=>'р','С'=>'с','Т'=>'т','У'=>'у','Ф'=>'ф','Х'=>'х','Ц'=>'ц','Ч'=>'ч','Ш'=>'ш','Щ'=>'щ','Ъ'=>'ъ','Ы'=>'ы','Ь'=>'ь','Э'=>'э','Ю'=>'ю','Я'=>'я'];
    return strtr(strtolower($text), $map);
}

function dossier_upper(string $text): string {
    if (function_exists('mb_strtoupper')) return mb_strtoupper($text, 'UTF-8');
    $map = ['а'=>'А','б'=>'Б','в'=>'В','г'=>'Г','д'=>'Д','е'=>'Е','ё'=>'Ё','ж'=>'Ж','з'=>'З','и'=>'И','й'=>'Й','к'=>'К','л'=>'Л','м'=>'М','н'=>'Н','о'=>'О','п'=>'П','р'=>'Р','с'=>'С','т'=>'Т','у'=>'У','ф'=>'Ф','х'=>'Х','ц'=>'Ц','ч'=>'Ч','ш'=>'Ш','щ'=>'Щ','ъ'=>'Ъ','ы'=>'Ы','ь'=>'Ь','э'=>'Э','ю'=>'Ю','я'=>'Я'];
    return strtr(strtoupper($text), $map);
}

function dossier_clean(string $text, int $limit = 600): string {
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $text) ?? $text;
    $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $text) ?? $text;
    $text = strip_tags($text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = trim($text);
    return dossier_cut($text, $limit);
}

function dossier_tz(): DateTimeZone {
    static $tz = null;
    if ($tz instanceof DateTimeZone) return $tz;
    try {
        $tz = new DateTimeZone(getenv('DOSSIER_TZ') ?: 'Europe/Moscow');
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }
    return $tz;
}

function dossier_now_utc(): string {
    return gmdate('c');
}

function dossier_local(?string $iso = null): string {
    try {
        $dt = new DateTimeImmutable($iso ?: 'now', new DateTimeZone('UTC'));
        return $dt->setTimezone(dossier_tz())->format('d.m.Y H:i:s');
    } catch (Throwable $e) {
        return date('d.m.Y H:i:s');
    }
}

function dossier_category_label(string $category): string {
    return [
        'confirmed' => 'Подтверждено',
        'probable' => 'Вероятно',
        'not_found' => 'Не найдено',
        'unchecked' => 'Не удалось проверить',
    ][$category] ?? 'Не проверено';
}

function dossier_category_color(string $category): string {
    return [
        'confirmed' => '#2ea043',
        'probable' => '#d29922',
        'not_found' => '#6e7681',
        'unchecked' => '#f0883e',
    ][$category] ?? '#6e7681';
}

/* -------------------------------------------------------------------------
 * Каталог публичных платформ
 * ---------------------------------------------------------------------- */

/**
 * @return array<string,array<string,mixed>>
 */
function dossier_platforms(): array {
    static $platforms = null;
    if (is_array($platforms)) return $platforms;

    $p = static fn(string $u): string => 'https://github.com/' . rawurlencode($u);
    $html = static fn(string $u, string $base): string => rtrim($base, '/') . '/' . rawurlencode($u);

    $platforms = [
        'github' => [
            'name' => 'GitHub', 'group' => 'Разработка', 'eval' => 'github', 'api' => true,
            'profile' => static fn(string $u): string => 'https://github.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://api.github.com/users/' . rawurlencode($u),
            'variant' => true,
        ],
        'gitlab' => [
            'name' => 'GitLab', 'group' => 'Разработка', 'eval' => 'gitlab', 'api' => true,
            'profile' => static fn(string $u): string => 'https://gitlab.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://gitlab.com/api/v4/users?username=' . rawurlencode($u),
            'variant' => true,
        ],
        'devto' => [
            'name' => 'DEV Community', 'group' => 'Разработка', 'eval' => 'devto', 'api' => true,
            'profile' => static fn(string $u): string => 'https://dev.to/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://dev.to/api/users/' . rawurlencode($u),
            'variant' => true,
        ],
        'reddit' => [
            'name' => 'Reddit', 'group' => 'Сообщества', 'eval' => 'reddit', 'api' => true,
            'profile' => static fn(string $u): string => 'https://www.reddit.com/user/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://www.reddit.com/user/' . rawurlencode($u) . '/about.json',
            'variant' => true,
        ],
        'bluesky' => [
            'name' => 'Bluesky', 'group' => 'Соцсети', 'eval' => 'bluesky', 'api' => true,
            'profile' => static fn(string $u): string => 'https://bsky.app/profile/' . rawurlencode($u) . '.bsky.social',
            'request' => static fn(string $u): string => 'https://public.api.bsky.app/xrpc/app.bsky.actor.searchActors?q=' . rawurlencode($u) . '&limit=25',
            'variant' => true,
        ],
        'mastodon' => [
            'name' => 'Mastodon', 'group' => 'Соцсети', 'eval' => 'mastodon', 'api' => true,
            'profile' => static fn(string $u): string => 'https://mastodon.social/@' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://mastodon.social/api/v1/accounts/lookup?acct=' . rawurlencode($u),
            'variant' => true,
        ],
        'keybase' => [
            'name' => 'Keybase', 'group' => 'Идентичность', 'eval' => 'keybase', 'api' => true,
            'profile' => static fn(string $u): string => 'https://keybase.io/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://keybase.io/_/api/1.0/user/lookup.json?usernames=' . rawurlencode($u) . '&fields=basics,profile',
        ],
        'hackernews' => [
            'name' => 'Hacker News', 'group' => 'Сообщества', 'eval' => 'hackernews', 'api' => true,
            'profile' => static fn(string $u): string => 'https://news.ycombinator.com/user?id=' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://hacker-news.firebaseio.com/v0/user/' . rawurlencode($u) . '.json',
            'variant' => true,
        ],
        'dockerhub' => [
            'name' => 'Docker Hub', 'group' => 'Разработка', 'eval' => 'dockerhub', 'api' => true,
            'profile' => static fn(string $u): string => 'https://hub.docker.com/u/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://hub.docker.com/v2/users/' . rawurlencode($u) . '/',
        ],
        'npm' => [
            'name' => 'npm', 'group' => 'Разработка', 'eval' => 'npm', 'api' => true,
            'profile' => static fn(string $u): string => 'https://www.npmjs.com/~' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://registry.npmjs.org/-/user/org.couchdb.user:' . rawurlencode($u),
        ],
        'stackoverflow' => [
            'name' => 'Stack Overflow', 'group' => 'Разработка', 'eval' => 'stackoverflow', 'api' => true,
            'profile' => static fn(string $u): string => 'https://stackoverflow.com/users?tab=Reputation&filter=all&search=' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://api.stackexchange.com/2.3/users?inname=' . rawurlencode($u) . '&site=stackoverflow&pagesize=10',
        ],
        'telegram' => [
            'name' => 'Telegram', 'group' => 'Мессенджеры', 'eval' => 'telegram', 'authoritative' => true,
            'profile' => static fn(string $u): string => 'https://t.me/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://t.me/' . rawurlencode($u),
            'variant' => true,
        ],
        'vk' => [
            'name' => 'ВКонтакте', 'group' => 'Соцсети', 'eval' => 'vk',
            'profile' => static fn(string $u): string => 'https://vk.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://vk.com/' . rawurlencode($u),
            'variant' => true,
        ],
        'ok' => [
            'name' => 'Одноклассники', 'group' => 'Соцсети', 'eval' => 'ok',
            'profile' => static fn(string $u): string => 'https://ok.ru/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://ok.ru/' . rawurlencode($u),
            'variant' => true,
        ],
        'youtube' => [
            'name' => 'YouTube', 'group' => 'Видео', 'eval' => 'youtube',
            'profile' => static fn(string $u): string => 'https://www.youtube.com/@' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.youtube.com/@' . rawurlencode($u),
            'variant' => true,
        ],
        'tiktok' => [
            'name' => 'TikTok', 'group' => 'Видео', 'eval' => 'tiktok',
            'profile' => static fn(string $u): string => 'https://www.tiktok.com/@' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.tiktok.com/@' . rawurlencode($u),
            'variant' => true,
        ],
        'twitch' => [
            'name' => 'Twitch', 'group' => 'Видео', 'eval' => 'twitch',
            'profile' => static fn(string $u): string => 'https://www.twitch.tv/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.twitch.tv/' . rawurlencode($u),
            'variant' => true,
        ],
        'instagram' => [
            'name' => 'Instagram', 'group' => 'Соцсети', 'eval' => 'instagram',
            'profile' => static fn(string $u): string => 'https://www.instagram.com/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://www.instagram.com/' . rawurlencode($u) . '/',
            'variant' => true,
        ],
        'pinterest' => [
            'name' => 'Pinterest', 'group' => 'Соцсети', 'eval' => 'pinterest',
            'profile' => static fn(string $u): string => 'https://www.pinterest.com/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://www.pinterest.com/' . rawurlencode($u) . '/',
        ],
        'soundcloud' => [
            'name' => 'SoundCloud', 'group' => 'Музыка', 'eval' => 'soundcloud',
            'profile' => static fn(string $u): string => 'https://soundcloud.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://soundcloud.com/' . rawurlencode($u),
            'variant' => true,
        ],
        'spotify' => [
            'name' => 'Spotify', 'group' => 'Музыка', 'eval' => 'spotify',
            'profile' => static fn(string $u): string => 'https://open.spotify.com/user/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://open.spotify.com/user/' . rawurlencode($u),
        ],
        'steam' => [
            'name' => 'Steam', 'group' => 'Игры', 'eval' => 'steam',
            'profile' => static fn(string $u): string => 'https://steamcommunity.com/id/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://steamcommunity.com/id/' . rawurlencode($u),
            'variant' => true,
        ],
        'behance' => [
            'name' => 'Behance', 'group' => 'Дизайн', 'eval' => 'behance',
            'profile' => static fn(string $u): string => 'https://www.behance.net/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.behance.net/' . rawurlencode($u),
        ],
        'dribbble' => [
            'name' => 'Dribbble', 'group' => 'Дизайн', 'eval' => 'dribbble',
            'profile' => static fn(string $u): string => 'https://dribbble.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://dribbble.com/' . rawurlencode($u),
        ],
        'medium' => [
            'name' => 'Medium', 'group' => 'Блоги', 'eval' => 'medium',
            'profile' => static fn(string $u): string => 'https://medium.com/@' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://medium.com/@' . rawurlencode($u),
        ],
        'habr' => [
            'name' => 'Habr', 'group' => 'Блоги', 'eval' => 'habr',
            'profile' => static fn(string $u): string => 'https://habr.com/ru/users/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://habr.com/ru/users/' . rawurlencode($u) . '/',
            'variant' => true,
        ],
        'livejournal' => [
            'name' => 'LiveJournal', 'group' => 'Блоги', 'eval' => 'livejournal', 'subdomain' => true,
            'profile' => static fn(string $u): string => 'https://' . strtolower($u) . '.livejournal.com/',
            'request' => static fn(string $u): string => 'https://' . strtolower($u) . '.livejournal.com/',
        ],
        'tumblr' => [
            'name' => 'Tumblr', 'group' => 'Блоги', 'eval' => 'tumblr', 'subdomain' => true,
            'profile' => static fn(string $u): string => 'https://' . strtolower($u) . '.tumblr.com/',
            'request' => static fn(string $u): string => 'https://' . strtolower($u) . '.tumblr.com/',
        ],
        'flickr' => [
            'name' => 'Flickr', 'group' => 'Фото', 'eval' => 'flickr',
            'profile' => static fn(string $u): string => 'https://www.flickr.com/people/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://www.flickr.com/people/' . rawurlencode($u) . '/',
        ],
        'vimeo' => [
            'name' => 'Vimeo', 'group' => 'Видео', 'eval' => 'vimeo',
            'profile' => static fn(string $u): string => 'https://vimeo.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://vimeo.com/' . rawurlencode($u),
        ],
        'codeforces' => [
            'name' => 'Codeforces', 'group' => 'Разработка', 'eval' => 'codeforces',
            'profile' => static fn(string $u): string => 'https://codeforces.com/profile/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://codeforces.com/profile/' . rawurlencode($u),
        ],
        'leetcode' => [
            'name' => 'LeetCode', 'group' => 'Разработка', 'eval' => 'leetcode',
            'profile' => static fn(string $u): string => 'https://leetcode.com/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://leetcode.com/' . rawurlencode($u) . '/',
        ],
        'kaggle' => [
            'name' => 'Kaggle', 'group' => 'Данные', 'eval' => 'kaggle',
            'profile' => static fn(string $u): string => 'https://www.kaggle.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.kaggle.com/' . rawurlencode($u),
        ],
        'bitbucket' => [
            'name' => 'Bitbucket', 'group' => 'Разработка', 'eval' => 'bitbucket',
            'profile' => static fn(string $u): string => 'https://bitbucket.org/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://bitbucket.org/' . rawurlencode($u) . '/',
        ],
        'codeberg' => [
            'name' => 'Codeberg', 'group' => 'Разработка', 'eval' => 'codeberg',
            'profile' => static fn(string $u): string => 'https://codeberg.org/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://codeberg.org/' . rawurlencode($u),
        ],
        'patreon' => [
            'name' => 'Patreon', 'group' => 'Монетизация', 'eval' => 'patreon',
            'profile' => static fn(string $u): string => 'https://www.patreon.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.patreon.com/' . rawurlencode($u),
        ],
        'aboutme' => [
            'name' => 'About.me', 'group' => 'Идентичность', 'eval' => 'aboutme',
            'profile' => static fn(string $u): string => 'https://about.me/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://about.me/' . rawurlencode($u),
        ],
        'linktree' => [
            'name' => 'Linktree', 'group' => 'Ссылки', 'eval' => 'linktree',
            'profile' => static fn(string $u): string => 'https://linktr.ee/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://linktr.ee/' . rawurlencode($u),
        ],
        'gravatar' => [
            'name' => 'Gravatar', 'group' => 'Идентичность', 'eval' => 'gravatar',
            'profile' => static fn(string $u): string => 'https://gravatar.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://gravatar.com/' . rawurlencode($u),
        ],
        'quora' => [
            'name' => 'Quora', 'group' => 'Сообщества', 'eval' => 'quora',
            'profile' => static fn(string $u): string => 'https://www.quora.com/profile/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.quora.com/profile/' . rawurlencode($u),
        ],
        'hackerone' => [
            'name' => 'HackerOne', 'group' => 'Кибербезопасность', 'eval' => 'hackerone',
            'profile' => static fn(string $u): string => 'https://hackerone.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://hackerone.com/' . rawurlencode($u),
        ],
        'producthunt' => [
            'name' => 'Product Hunt', 'group' => 'Стартапы', 'eval' => 'producthunt',
            'profile' => static fn(string $u): string => 'https://www.producthunt.com/@' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.producthunt.com/@' . rawurlencode($u),
        ],
        'hashnode' => [
            'name' => 'Hashnode', 'group' => 'Блоги', 'eval' => 'hashnode',
            'profile' => static fn(string $u): string => 'https://hashnode.com/@' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://hashnode.com/@' . rawurlencode($u),
        ],
        'codepen' => [
            'name' => 'CodePen', 'group' => 'Разработка', 'eval' => 'codepen',
            'profile' => static fn(string $u): string => 'https://codepen.io/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://codepen.io/' . rawurlencode($u),
        ],
        'hackerrank' => [
            'name' => 'HackerRank', 'group' => 'Разработка', 'eval' => 'hackerrank',
            'profile' => static fn(string $u): string => 'https://www.hackerrank.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.hackerrank.com/' . rawurlencode($u),
        ],
        'pypi' => [
            'name' => 'PyPI', 'group' => 'Разработка', 'eval' => 'pypi',
            'profile' => static fn(string $u): string => 'https://pypi.org/user/' . rawurlencode($u) . '/',
            'request' => static fn(string $u): string => 'https://pypi.org/user/' . rawurlencode($u) . '/',
        ],
        'bandcamp' => [
            'name' => 'Bandcamp', 'group' => 'Музыка', 'eval' => 'bandcamp', 'subdomain' => true,
            'profile' => static fn(string $u): string => 'https://' . strtolower($u) . '.bandcamp.com/',
            'request' => static fn(string $u): string => 'https://' . strtolower($u) . '.bandcamp.com/',
        ],
        'x' => [
            'name' => 'X (Twitter)', 'group' => 'Соцсети', 'eval' => 'blocked', 'blocked' => true,
            'blocked_reason' => 'Платформа ограничивает автоматический доступ и требует вход/JavaScript. Проверьте профиль вручную.',
            'profile' => static fn(string $u): string => 'https://x.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://x.com/' . rawurlencode($u),
        ],
        'facebook' => [
            'name' => 'Facebook', 'group' => 'Соцсети', 'eval' => 'blocked', 'blocked' => true,
            'blocked_reason' => 'Платформа требует вход и ограничивает автоматический доступ. Проверьте профиль вручную.',
            'profile' => static fn(string $u): string => 'https://www.facebook.com/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.facebook.com/' . rawurlencode($u),
        ],
        'threads' => [
            'name' => 'Threads', 'group' => 'Соцсети', 'eval' => 'blocked', 'blocked' => true,
            'blocked_reason' => 'Платформа требует вход и ограничивает автоматический доступ. Проверьте профиль вручную.',
            'profile' => static fn(string $u): string => 'https://www.threads.net/@' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.threads.net/@' . rawurlencode($u),
        ],
        'linkedin' => [
            'name' => 'LinkedIn', 'group' => 'Профессиональные', 'eval' => 'blocked', 'blocked' => true,
            'blocked_reason' => 'Платформа требует вход и возвращает защитную страницу. Проверьте профиль вручную.',
            'profile' => static fn(string $u): string => 'https://www.linkedin.com/in/' . rawurlencode($u),
            'request' => static fn(string $u): string => 'https://www.linkedin.com/in/' . rawurlencode($u),
        ],
    ];

    return $platforms;
}

/* -------------------------------------------------------------------------
 * HTTP (параллельные запросы)
 * ---------------------------------------------------------------------- */

/**
 * @param array<string,array{url:string,headers?:array<int,string>}> $requests
 * @return array<string,array{status:int,body:string,url:string,error:string,errno:int,time:float}>
 */
function dossier_http_multi(array $requests, int $concurrency = 24, int $timeout = 6, float $budget = 24.0): array {
    $results = [];
    if (!$requests) return $results;
    if (!function_exists('curl_multi_init')) {
        // Резервный HTTP-клиент для хостингов без расширения cURL.
        // Запросы выполняются последовательно в пределах общего временного бюджета.
        if (!filter_var((string)ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            foreach ($requests as $key => $request) {
                $results[$key] = [
                    'status' => 0, 'body' => '', 'url' => (string)($request['url'] ?? ''),
                    'error' => 'Недоступны cURL и allow_url_fopen', 'errno' => 0, 'time' => 0.0,
                ];
            }
            return $results;
        }

        $deadline = microtime(true) + max(3.0, $budget);
        $maxBytes = 262144;
        $ua = 'Mozilla/5.0 (compatible; KasparovOSINT/2.0)';
        foreach ($requests as $key => $request) {
            $url = (string)($request['url'] ?? '');
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $results[$key] = ['status' => 0, 'body' => '', 'url' => $url, 'error' => 'превышен общий лимит времени', 'errno' => 28, 'time' => 0.0];
                continue;
            }
            if (!preg_match('~^https?://~i', $url)) {
                $results[$key] = ['status' => 0, 'body' => '', 'url' => $url, 'error' => 'недопустимый URL источника', 'errno' => 0, 'time' => 0.0];
                continue;
            }

            $headers = array_merge([
                'Accept: application/json, text/html;q=0.9, */*;q=0.8',
                'Accept-Language: ru-RU,ru;q=0.9,en-US;q=0.8,en;q=0.7',
                'Cache-Control: no-cache',
            ], array_values((array)($request['headers'] ?? [])));
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers),
                    'user_agent' => $ua,
                    'timeout' => max(1, min($timeout, (int)ceil($remaining))),
                    'ignore_errors' => true,
                    'follow_location' => 1,
                    'max_redirects' => 3,
                    'protocol_version' => 1.1,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);

            $startedAt = microtime(true);
            $http_response_header = [];
            $stream = @fopen($url, 'rb', false, $context);
            $body = '';
            $status = 0;
            $error = '';
            $errno = 0;
            if (is_resource($stream)) {
                while (!feof($stream) && strlen($body) < $maxBytes) {
                    $chunk = @fread($stream, min(8192, $maxBytes - strlen($body)));
                    if (!is_string($chunk) || $chunk === '') break;
                    $body .= $chunk;
                }
                $streamMeta = stream_get_meta_data($stream);
                if (!empty($streamMeta['timed_out'])) {
                    $error = 'истекло время ожидания';
                    $errno = 28;
                }
                fclose($stream);
            } else {
                $last = error_get_last();
                $error = is_array($last) ? (string)($last['message'] ?? 'ошибка HTTP-запроса') : 'ошибка HTTP-запроса';
            }
            foreach ((array)$http_response_header as $headerLine) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~i', (string)$headerLine, $match)) {
                    $status = (int)$match[1]; // последний статус учитывает редиректы
                }
            }
            $results[$key] = [
                'status' => $status,
                'body' => $body,
                'url' => $url,
                'error' => $error,
                'errno' => $errno,
                'time' => microtime(true) - $startedAt,
            ];
        }
        return $results;
    }

    $queue = array_keys($requests);
    $mh = curl_multi_init();
    $active = [];
    $deadline = microtime(true) + max(3.0, $budget);
    $maxBytes = 262144;
    $ua = 'Mozilla/5.0 (compatible; KasparovOSINT/2.0; +https://kasparovt3.temp.swtest.ru/)';

    $start = static function (string $key) use (&$requests, &$mh, &$active, $timeout, $maxBytes, $ua): void {
        $request = $requests[$key];
        $ch = curl_init((string)$request['url']);
        if ($ch === false) return;
        $headers = array_merge([
            'Accept: application/json, text/html;q=0.9, */*;q=0.8',
            'Accept-Language: ru-RU,ru;q=0.9,en-US;q=0.8,en;q=0.7',
            'Cache-Control: no-cache',
        ], array_values((array)($request['headers'] ?? [])));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => $ua,
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PRIVATE => $key,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($key, $maxBytes): int {
                $length = strlen($chunk);
                $current = (string)($GLOBALS['__dossier_bodies'][$key] ?? '');
                if (strlen($current) < $maxBytes) {
                    $GLOBALS['__dossier_bodies'][$key] = $current . substr($chunk, 0, $maxBytes - strlen($current));
                }
                return $length;
            },
        ]);
        curl_multi_add_handle($mh, $ch);
        $active[$key] = $ch;
    };

    while (true) {
        while ($queue && count($active) < $concurrency && microtime(true) < $deadline) {
            $start((string)array_shift($queue));
        }
        if (!$active) break;

        do {
            $mrc = curl_multi_exec($mh, $running);
        } while ($mrc === CURLM_CALL_MULTI_PERFORM);

        if ($running) {
            $selected = curl_multi_select($mh, 0.35);
            if ($selected === -1) usleep(50000);
        }

        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $key = (string)curl_getinfo($ch, CURLINFO_PRIVATE);
            $errno = (int)curl_errno($ch);
            $error = $errno !== 0 ? (curl_error($ch) ?: 'network error') : '';
            $results[$key] = [
                'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'body' => dossier_http_take_body($key),
                'url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
                'error' => $error,
                'errno' => $errno,
                'time' => (float)curl_getinfo($ch, CURLINFO_TOTAL_TIME),
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($active[$key]);
        }

        if (microtime(true) > $deadline) {
            foreach ($active as $key => $ch) {
                $results[$key] = ['status' => 0, 'body' => dossier_http_take_body($key), 'url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), 'error' => 'превышен лимит времени', 'errno' => 28, 'time' => 0.0];
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            $active = [];
            foreach ($queue as $key) {
                $results[(string)$key] = ['status' => 0, 'body' => '', 'url' => (string)($requests[$key]['url'] ?? ''), 'error' => 'превышен лимит времени', 'errno' => 28, 'time' => 0.0];
            }
            $queue = [];
            break;
        }
        if (!$running && !$queue) break;
    }

    curl_multi_close($mh);
    return $results;
}

/** @var array<string,string> */
$GLOBALS['__dossier_bodies'] = [];

function dossier_http_store_body(string $key, string $body): void {
    $GLOBALS['__dossier_bodies'][$key] = $body;
}

function dossier_http_take_body(string $key): string {
    $body = (string)($GLOBALS['__dossier_bodies'][$key] ?? '');
    unset($GLOBALS['__dossier_bodies'][$key]);
    return $body;
}

/* -------------------------------------------------------------------------
 * Разбор ответов
 * ---------------------------------------------------------------------- */

function dossier_http_store_body_fix(string $key, string $body): void {
    dossier_http_store_body($key, $body);
}

function dossier_html_meta(string $html): array {
    $meta = ['title' => '', 'og_title' => '', 'description' => '', 'image' => '', 'canonical' => ''];
    if ($html === '') return $meta;
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
        $meta['title'] = dossier_clean($m[1], 220);
    }
    foreach (['og:title' => 'og_title', 'og:description' => 'description', 'og:image' => 'image'] as $property => $field) {
        $pattern = '/<meta[^>]+(?:property|name)\s*=\s*["\']' . preg_quote($property, '/') . '["\'][^>]*content\s*=\s*["\']([^"\']*)["\']/is';
        if (preg_match($pattern, $html, $m)) {
            $meta[$field] = dossier_clean($m[1], 500);
            continue;
        }
        $pattern = '/<meta[^>]+content\s*=\s*["\']([^"\']*)["\'][^>]*(?:property|name)\s*=\s*["\']' . preg_quote($property, '/') . '["\']/is';
        if (preg_match($pattern, $html, $m)) {
            $meta[$field] = dossier_clean($m[1], 500);
        }
    }
    if (preg_match('/<link[^>]+rel\s*=\s*["\']canonical["\'][^>]+href\s*=\s*["\']([^"\']+)["\']/is', $html, $m)) {
        $meta['canonical'] = trim($m[1]);
    }
    return $meta;
}

function dossier_valid_https(?string $url): string {
    $url = trim((string)$url);
    return preg_match('~^https://~i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
}

function dossier_json(array $response): ?array {
    $body = (string)($response['body'] ?? '');
    if ($body === '') return null;
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function dossier_record_base(string $platformId, string $username, string $category, array $extra = []): array {
    $platforms = dossier_platforms();
    $platform = $platforms[$platformId] ?? ['name' => $platformId, 'group' => 'Источник'];
    $profile = isset($platform['profile']) && is_callable($platform['profile']) ? (string)$platform['profile']($username) : '';
    return array_merge([
        'platform_id' => $platformId,
        'platform' => (string)($platform['name'] ?? $platformId),
        'group' => (string)($platform['group'] ?? 'Источник'),
        'category' => $category,
        'status' => $category,
        'username' => $username,
        'display_name' => '',
        'url' => $profile,
        'source_url' => $profile,
        'method' => 'public_page',
        'http_code' => 0,
        'checked_at' => dossier_now_utc(),
        'checked_at_local' => dossier_local(),
        'confidence' => $category === 'confirmed' ? 95 : ($category === 'probable' ? 60 : 0),
        'evidence' => '',
        'avatar' => '',
        'bio' => '',
        'website' => '',
        'location' => '',
        'created_at' => '',
        'followers' => null,
        'fields' => [],
        'note' => '',
        'from_cache' => false,
    ], $extra);
}

function dossier_profile_fields(array $pairs): array {
    $out = [];
    foreach ($pairs as $label => $value) {
        if ($value === null || $value === '' || $value === [] || $value === 0 || $value === '0') continue;
        if (is_array($value)) $value = implode(', ', array_map('strval', $value));
        $out[(string)$label] = dossier_clean((string)$value, 300);
    }
    return $out;
}

/**
 * Оценка ответа платформы.
 * @return array{category:string,record:array}
 */
function dossier_evaluate_platform(string $platformId, string $username, array $response): array {
    $platforms = dossier_platforms();
    $platform = $platforms[$platformId] ?? [];
    $eval = (string)($platform['eval'] ?? 'html');
    $status = (int)($response['status'] ?? 0);
    $body = (string)($response['body'] ?? '');
    $error = (string)($response['error'] ?? '');
    $errno = (int)($response['errno'] ?? 0);
    $effective = (string)($response['url'] ?? '');
    $profileUrl = isset($platform['profile']) && is_callable($platform['profile']) ? (string)$platform['profile']($username) : $effective;
    $apiUrl = isset($platform['request']) && is_callable($platform['request']) ? (string)$platform['request']($username) : $effective;

    $base = dossier_record_base($platformId, $username, 'unchecked', [
        'url' => $profileUrl,
        'source_url' => $apiUrl ?: $profileUrl,
        'http_code' => $status,
    ]);
    $base['method'] = !empty($platform['api']) ? 'official_api' : 'public_page';

    if ($error !== '' || $status === 0) {
        if (in_array($errno, [6, 7], true) && !empty($platform['subdomain'])) {
            $base['category'] = 'not_found';
            $base['status'] = 'not_found';
            $base['evidence'] = 'Поддомен не существует (DNS).';
            $base['note'] = 'Источник ответил ошибкой DNS; профиль не обнаружен.';
            $base['confidence'] = 0;
            return ['category' => 'not_found', 'record' => $base];
        }
        $base['evidence'] = 'Запрос не выполнен: ' . ($error !== '' ? $error : 'нет ответа');
        $base['note'] = 'Источник недоступен или ограничил доступ. Это не означает отсутствие профиля.';
        return ['category' => 'unchecked', 'record' => $base];
    }

    if (in_array($status, [401, 403, 407, 429, 451, 999], true)) {
        $base['evidence'] = 'HTTP ' . $status . ': доступ ограничен платформой.';
        $base['note'] = 'Требуется вход, капча или исчерпан лимит запросов. Проверьте вручную.';
        return ['category' => 'unchecked', 'record' => $base];
    }
    if ($status >= 500) {
        $base['evidence'] = 'HTTP ' . $status . ': ошибка на стороне платформы.';
        $base['note'] = 'Повторите проверку позже.';
        return ['category' => 'unchecked', 'record' => $base];
    }
    if (in_array($status, [404, 410], true)) {
        $base['category'] = 'not_found';
        $base['status'] = 'not_found';
        $base['evidence'] = 'HTTP ' . $status . ': страница профиля не существует.';
        $base['note'] = 'На момент проверки профиль не найден.';
        return ['category' => 'not_found', 'record' => $base];
    }

    $meta = dossier_html_meta($body);
    $title = $meta['og_title'] !== '' ? $meta['og_title'] : $meta['title'];
    $description = $meta['description'];
    $avatar = dossier_valid_https($meta['image']);

    $negative = static function (array $needles) use ($body): string {
        $haystack = dossier_lower($body);
        foreach ($needles as $needle) {
            if ($needle !== '' && strpos($haystack, dossier_lower($needle)) !== false) return $needle;
        }
        return '';
    };

    $notFoundMarkers = [
        'instagram' => ['sorry, this page isn\'t available', 'страница недоступна'],
        'vk' => ['такой страницы нет', 'page not found', 'ошибка 404'],
        'ok' => ['страница не найдена', 'not found'],
        'tiktok' => ['couldn\'t find this account', 'не удалось найти этот аккаунт', 'profile not found'],
        'steam' => ['the specified profile could not be found', 'указанный профиль не найден'],
        'codeforces' => ['user not found', 'пользователь не найден'],
        'twitch' => ['channel not found', 'канал не найден'],
        'youtube' => ['this page isn\'t available', 'эта страница недоступна'],
        'quora' => ['page not found', 'страница не найдена'],
        'gravatar' => ['profile not found', 'not found'],
    ];
    $marker = $negative($notFoundMarkers[$eval] ?? []);
    if ($marker !== '') {
        $base['category'] = 'not_found';
        $base['status'] = 'not_found';
        $base['evidence'] = 'Страница сообщает об отсутствии профиля.';
        $base['note'] = 'Маркер отсутствия: «' . dossier_cut($marker, 90) . '».';
        return ['category' => 'not_found', 'record' => $base];
    }

    if ($status < 200 || $status >= 400) {
        $base['evidence'] = 'HTTP ' . $status . ': неоднозначный ответ источника.';
        $base['note'] = 'Проверьте профиль вручную.';
        return ['category' => 'unchecked', 'record' => $base];
    }

    $lowerBody = dossier_lower($body);
    $lowerUser = dossier_lower($username);
    $positive = false;
    $confirmed = false;
    $displayName = '';
    $bio = $description;
    $website = '';
    $location = '';
    $created = '';
    $followers = null;
    $fields = [];
    $evidence = '';

    switch ($eval) {
        case 'github':
            $json = dossier_json($response);
            if (is_array($json) && isset($json['login']) && strcasecmp((string)$json['login'], $username) === 0) {
                $confirmed = true;
                $positive = true;
                $displayName = dossier_clean((string)($json['name'] ?? $username), 160);
                $bio = dossier_clean((string)($json['bio'] ?? ''), 400);
                $website = dossier_valid_https($json['blog'] ?? '') ?: dossier_valid_https($json['html_url'] ?? '');
                $location = dossier_clean((string)($json['location'] ?? ''), 120);
                $created = (string)($json['created_at'] ?? '');
                $followers = (int)($json['followers'] ?? 0);
                $avatar = dossier_valid_https($json['avatar_url'] ?? '');
                $fields = dossier_profile_fields([
                    'Логин' => $json['login'] ?? $username,
                    'Имя' => $json['name'] ?? '',
                    'Публичные репозитории' => $json['public_repos'] ?? 0,
                    'Подписчики' => $json['followers'] ?? 0,
                    'Создан' => $created !== '' ? dossier_local($created) : '',
                    'Сайт' => $json['blog'] ?? '',
                    'Локация' => $location,
                ]);
                $evidence = 'Официальный API GitHub вернул точное совпадение login.';
            } elseif (is_array($json) && isset($json['message'])) {
                $evidence = 'API GitHub: ' . dossier_clean((string)$json['message'], 120);
            }
            break;

        case 'gitlab':
            $json = dossier_json($response);
            if (is_array($json)) {
                foreach ($json as $item) {
                    if (is_array($item) && isset($item['username']) && strcasecmp((string)$item['username'], $username) === 0) {
                        $confirmed = true;
                        $positive = true;
                        $displayName = dossier_clean((string)($item['name'] ?? $username), 160);
                        $bio = dossier_clean((string)($item['bio'] ?? ''), 400);
                        $website = dossier_valid_https($item['web_url'] ?? '');
                        $location = dossier_clean((string)($item['location'] ?? ''), 120);
                        $created = (string)($item['created_at'] ?? '');
                        $followers = isset($item['followers']) ? (int)$item['followers'] : null;
                        $avatar = dossier_valid_https($item['avatar_url'] ?? '');
                        $fields = dossier_profile_fields([
                            'Логин' => $item['username'] ?? $username,
                            'Имя' => $item['name'] ?? '',
                            'Статус' => $item['state'] ?? '',
                            'Создан' => $created !== '' ? dossier_local($created) : '',
                            'Локация' => $location,
                        ]);
                        $evidence = 'Официальный API GitLab вернул точное совпадение username.';
                        break;
                    }
                }
            }
            break;

        case 'devto':
            $json = dossier_json($response);
            if (is_array($json) && isset($json['username']) && strcasecmp((string)$json['username'], $username) === 0) {
                $confirmed = true;
                $positive = true;
                $displayName = dossier_clean((string)($json['name'] ?? $username), 160);
                $bio = dossier_clean((string)($json['summary'] ?? ''), 400);
                $website = dossier_valid_https($json['website_url'] ?? '') ?: dossier_valid_https($json['url'] ?? '');
                $location = dossier_clean((string)($json['location'] ?? ''), 120);
                $avatar = dossier_valid_https($json['profile_image'] ?? '');
                $fields = dossier_profile_fields([
                    'Логин' => $json['username'] ?? $username,
                    'Имя' => $json['name'] ?? '',
                    'Локация' => $location,
                ]);
                $evidence = 'Официальный API DEV Community вернул точное совпадение username.';
            }
            break;

        case 'reddit':
            $json = dossier_json($response);
            $name = (string)($json['data']['name'] ?? '');
            if ($name !== '' && strcasecmp($name, $username) === 0) {
                $confirmed = true;
                $positive = true;
                $displayName = $name;
                $bio = dossier_clean((string)($json['data']['subreddit']['public_description'] ?? ''), 400);
                $created = isset($json['data']['created_utc']) ? gmdate('c', (int)$json['data']['created_utc']) : '';
                $followers = isset($json['data']['total_karma']) ? (int)$json['data']['total_karma'] : null;
                $avatar = dossier_valid_https($json['data']['icon_img'] ?? '');
                $fields = dossier_profile_fields([
                    'Логин' => $name,
                    'Карма' => $json['data']['total_karma'] ?? 0,
                    'Создан' => $created !== '' ? dossier_local($created) : '',
                ]);
                $evidence = 'Публичный endpoint Reddit вернул точное совпадение имени пользователя.';
            }
            break;

        case 'bluesky':
            $json = dossier_json($response);
            $actors = is_array($json['actors'] ?? null) ? $json['actors'] : [];
            foreach ($actors as $actor) {
                if (!is_array($actor)) continue;
                $handle = strtolower((string)($actor['handle'] ?? ''));
                $local = explode('.', $handle)[0] ?? '';
                if ($local === $lowerUser) {
                    $confirmed = true;
                    $positive = true;
                    $displayName = dossier_clean((string)($actor['displayName'] ?? $handle), 160);
                    $bio = dossier_clean((string)($actor['description'] ?? ''), 400);
                    $avatar = dossier_valid_https($actor['avatar'] ?? '');
                    $profileUrl = 'https://bsky.app/profile/' . rawurlencode($handle);
                    $fields = dossier_profile_fields([
                        'Handle' => $actor['handle'] ?? '',
                        'Имя' => $actor['displayName'] ?? '',
                    ]);
                    $evidence = 'Публичный API Bluesky вернул точное совпадение handle.';
                    break;
                }
            }
            break;

        case 'mastodon':
            $json = dossier_json($response);
            if (is_array($json) && isset($json['username']) && strcasecmp((string)$json['username'], $username) === 0) {
                $confirmed = true;
                $positive = true;
                $displayName = dossier_clean((string)($json['display_name'] ?? $username), 160);
                $bio = dossier_clean((string)($json['note'] ?? ''), 400);
                $created = (string)($json['created_at'] ?? '');
                $followers = isset($json['followers_count']) ? (int)$json['followers_count'] : null;
                $avatar = dossier_valid_https($json['avatar'] ?? '');
                $profileUrl = dossier_valid_https($json['url'] ?? '') ?: $profileUrl;
                $fields = dossier_profile_fields([
                    'Логин' => $json['username'] ?? $username,
                    'Имя' => $json['display_name'] ?? '',
                    'Подписчики' => $json['followers_count'] ?? 0,
                    'Создан' => $created !== '' ? dossier_local($created) : '',
                ]);
                $evidence = 'Публичный API Mastodon вернул точное совпадение username.';
            }
            break;

        case 'keybase':
            $json = dossier_json($response);
            $them = is_array($json['them'] ?? null) ? $json['them'] : [];
            foreach ($them as $item) {
                $login = (string)($item['basics']['username'] ?? '');
                if ($login !== '' && strcasecmp($login, $username) === 0) {
                    $confirmed = true;
                    $positive = true;
                    $displayName = dossier_clean((string)($item['profile']['full_name'] ?? $login), 160);
                    $bio = dossier_clean((string)($item['profile']['bio'] ?? ''), 400);
                    $location = dossier_clean((string)($item['profile']['location'] ?? ''), 120);
                    $website = dossier_valid_https($item['profile']['website'] ?? '');
                    $avatar = dossier_valid_https($item['pictures']['primary']['url'] ?? '');
                    $fields = dossier_profile_fields([
                        'Логин' => $login,
                        'Имя' => $item['profile']['full_name'] ?? '',
                        'Локация' => $location,
                        'Сайт' => $item['profile']['website'] ?? '',
                    ]);
                    $evidence = 'Публичный API Keybase вернул точное совпадение username.';
                    break;
                }
            }
            break;

        case 'hackernews':
            $json = dossier_json($response);
            if (is_array($json) && isset($json['id']) && strcasecmp((string)$json['id'], $username) === 0) {
                $confirmed = true;
                $positive = true;
                $displayName = (string)$json['id'];
                $bio = dossier_clean((string)($json['about'] ?? ''), 400);
                $created = isset($json['created']) ? gmdate('c', (int)$json['created']) : '';
                $followers = isset($json['karma']) ? (int)$json['karma'] : null;
                $fields = dossier_profile_fields([
                    'Логин' => $json['id'],
                    'Карма' => $json['karma'] ?? 0,
                    'Создан' => $created !== '' ? dossier_local($created) : '',
                ]);
                $evidence = 'Публичный API Hacker News вернул точное совпадение id.';
            }
            break;

        case 'dockerhub':
            $json = dossier_json($response);
            if (is_array($json) && isset($json['username']) && strcasecmp((string)$json['username'], $username) === 0) {
                $confirmed = true;
                $positive = true;
                $displayName = dossier_clean((string)($json['full_name'] ?? $json['username']), 160);
                $bio = dossier_clean((string)($json['affiliation'] ?? ''), 400);
                $location = dossier_clean((string)($json['location'] ?? ''), 120);
                $avatar = dossier_valid_https($json['gravatar_url'] ?? '');
                $fields = dossier_profile_fields([
                    'Логин' => $json['username'],
                    'Имя' => $json['full_name'] ?? '',
                    'Компания' => $json['company'] ?? '',
                    'Локация' => $location,
                ]);
                $evidence = 'Публичный API Docker Hub вернул точное совпадение username.';
            }
            break;

        case 'npm':
            $json = dossier_json($response);
            if (is_array($json) && isset($json['name']) && strcasecmp((string)$json['name'], $username) === 0) {
                $confirmed = true;
                $positive = true;
                $displayName = (string)$json['name'];
                $fields = dossier_profile_fields(['Логин' => $json['name']]);
                $evidence = 'Публичный registry npm вернул точное совпадение имени пользователя.';
            }
            break;

        case 'stackoverflow':
            $json = dossier_json($response);
            $items = is_array($json['items'] ?? null) ? $json['items'] : [];
            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $name = dossier_clean((string)($item['display_name'] ?? ''), 160);
                if ($name !== '' && (strcasecmp($name, $username) === 0 || stripos($name, $username) !== false)) {
                    $positive = true;
                    $displayName = $name;
                    $followers = isset($item['reputation']) ? (int)$item['reputation'] : null;
                    $avatar = dossier_valid_https($item['profile_image'] ?? '');
                    $profileUrl = dossier_valid_https($item['link'] ?? '') ?: $profileUrl;
                    $created = isset($item['creation_date']) ? gmdate('c', (int)$item['creation_date']) : '';
                    $fields = dossier_profile_fields([
                        'Имя' => $name,
                        'Репутация' => $item['reputation'] ?? 0,
                        'Создан' => $created !== '' ? dossier_local($created) : '',
                    ]);
                    $evidence = 'Публичный API Stack Exchange вернул профиль с совпадающим именем (не username).';
                    break;
                }
            }
            break;

        case 'telegram':
            if (strpos($body, 'tgme_page_title') !== false || strpos($body, 'tgme_page_extra') !== false) {
                $confirmed = true;
                $positive = true;
                $displayName = $title !== '' ? $title : $username;
                if (preg_match('/<div class="tgme_page_extra">(.*?)<\/div>/is', $body, $m)) {
                    $followersText = dossier_clean($m[1], 100);
                    $fields['Аудитория'] = $followersText;
                }
                $evidence = 'Публичная страница t.me содержит карточку пользователя/канала.';
            }
            break;

        default:
            if ($eval === 'html' || $eval === 'youtube' || $eval === 'tiktok' || $eval === 'twitch' || $eval === 'instagram' || $eval === 'vk' || $eval === 'ok' || $eval === 'pinterest' || $eval === 'soundcloud' || $eval === 'spotify' || $eval === 'steam' || $eval === 'behance' || $eval === 'dribbble' || $eval === 'medium' || $eval === 'habr' || $eval === 'livejournal' || $eval === 'tumblr' || $eval === 'flickr' || $eval === 'vimeo' || $eval === 'codeforces' || $eval === 'leetcode' || $eval === 'kaggle' || $eval === 'bitbucket' || $eval === 'codeberg' || $eval === 'patreon' || $eval === 'aboutme' || $eval === 'linktree' || $eval === 'gravatar' || $eval === 'quora' || $eval === 'hackerone' || $eval === 'producthunt' || $eval === 'hashnode' || $eval === 'codepen' || $eval === 'hackerrank' || $eval === 'pypi' || $eval === 'bandcamp') {
                $markers = [
                    'youtube' => ['"channelId"', 'og:title'],
                    'tiktok' => ['"uniqueId"', '"userInfo"'],
                    'twitch' => ['"login"', '"displayName"'],
                    'instagram' => ['"username":"' . $lowerUser . '"', '"edge_owner_to_timeline_media"'],
                    'vk' => ['og:title', 'profile_'],
                    'ok' => ['og:title', 'profile'],
                    'pinterest' => ['og:title', '"username"'],
                    'soundcloud' => ['og:title', '"username"'],
                    'spotify' => ['og:title', 'music:musician'],
                    'steam' => ['og:title', 'profile_header'],
                    'behance' => ['og:title', '"username"'],
                    'dribbble' => ['og:title', '"username"'],
                    'medium' => ['og:title', '"username"'],
                    'habr' => ['og:title', '"username"'],
                    'livejournal' => ['og:title', 'lj'],
                    'tumblr' => ['og:title', 'tumblr'],
                    'flickr' => ['og:title', 'flickr'],
                    'vimeo' => ['og:title', 'vimeo'],
                    'codeforces' => ['og:title', 'user-rank'],
                    'leetcode' => ['og:title', 'leetcode'],
                    'kaggle' => ['og:title', 'kaggle'],
                    'bitbucket' => ['og:title', 'bitbucket'],
                    'codeberg' => ['og:title', 'codeberg'],
                    'patreon' => ['og:title', 'patreon'],
                    'aboutme' => ['og:title', 'about.me'],
                    'linktree' => ['og:title', 'linktr.ee'],
                    'gravatar' => ['og:title', 'gravatar'],
                    'quora' => ['og:title', 'quora'],
                    'hackerone' => ['og:title', 'hackerone'],
                    'producthunt' => ['og:title', 'product hunt'],
                    'hashnode' => ['og:title', 'hashnode'],
                    'codepen' => ['og:title', 'codepen'],
                    'hackerrank' => ['og:title', 'hackerrank'],
                    'pypi' => ['og:title', 'pypi'],
                    'bandcamp' => ['og:title', 'bandcamp'],
                ];
                foreach ($markers[$eval] ?? ['og:title'] as $needle) {
                    if (strpos($lowerBody, dossier_lower($needle)) !== false) { $positive = true; break; }
                }
                if ($positive && ($title === '' || preg_match('/\b(404|not found|page not found)\b/i', $title))) $positive = false;
                if ($positive) $displayName = $title !== '' ? $title : $username;
                $evidence = 'Публичная страница ответила HTTP 200 и содержит признаки профиля.';
            }
            break;
    }

    if ($confirmed) {
        $category = 'confirmed';
        $confidence = 98;
    } elseif ($positive) {
        $category = 'probable';
        $confidence = 65;
    } else {
        $category = 'unchecked';
        $confidence = 0;
        if ($evidence === '') $evidence = 'Страница ответила HTTP ' . $status . ', но признаки профиля не обнаружены (возможна антибот-защита).';
    }

    $record = dossier_record_base($platformId, $username, $category, [
        'display_name' => $displayName !== '' ? $displayName : $username,
        'url' => $profileUrl,
        'source_url' => $apiUrl ?: $profileUrl,
        'http_code' => $status,
        'confidence' => $confidence,
        'evidence' => $evidence,
        'avatar' => $avatar,
        'bio' => $bio,
        'website' => $website,
        'location' => $location,
        'created_at' => $created,
        'followers' => $followers,
        'fields' => $fields,
        'note' => $category === 'probable' ? 'Совпадение по публичной странице; требуется ручная проверка.' : ($category === 'unchecked' ? 'Источник не позволил однозначно подтвердить или опровергнуть профиль.' : ''),
    ]);
    $record['method'] = !empty($platform['api']) ? 'official_api' : 'public_page';
    return ['category' => $category, 'record' => $record];
}

/* -------------------------------------------------------------------------
 * Варианты username, похожие имена
 * ---------------------------------------------------------------------- */

function dossier_username_variants(string $username, int $limit = 4): array {
    $username = trim($username);
    if ($username === '') return [];
    $variants = [];
    $add = static function (string $value, int $similarity, string $reason) use (&$variants, $username): void {
        $value = trim($value, " \t\n\r\0\x0B.-_");
        if ($value === '' || strlen($value) < 2 || strlen($value) > 39) return;
        if (strcasecmp($value, $username) === 0) return;
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $value)) return;
        $key = strtolower($value);
        if (isset($variants[$key])) return;
        $variants[$key] = ['username' => $value, 'similarity' => $similarity, 'reason' => $reason];
    };

    $clean = preg_replace('/[._-]+/', '', $username) ?? $username;
    if ($clean !== '' && $clean !== $username) $add($clean, 94, 'без разделителей');
    foreach (['.', '_', '-'] as $sep) {
        $add(preg_replace('/[._-]+/', $sep, $username) ?? $username, 92, 'разделитель «' . $sep . '»');
    }
    $lower = strtolower($username);
    if ($lower !== $username) $add($lower, 88, 'нижний регистр');
    if (strpos($username, '.') !== false) $add(str_replace('.', '', $username), 90, 'точка удалена');
    if (strpos($username, '_') !== false) $add(str_replace('_', '', $username), 90, 'подчёркивание удалено');
    if (strpos($username, '-') !== false) $add(str_replace('-', '', $username), 90, 'дефис удалён');

    uasort($variants, static fn(array $a, array $b): int => $b['similarity'] <=> $a['similarity']);
    return array_slice(array_values($variants), 0, max(1, $limit));
}

function dossier_search_sources(): array {
    return [
        'github_search' => [
            'name' => 'GitHub Search', 'group' => 'Поиск username', 'platform' => 'GitHub', 'eval' => 'github_search',
            'request' => static fn(string $u): string => 'https://api.github.com/search/users?q=' . rawurlencode($u) . '+in:login&per_page=30',
        ],
        'gitlab_search' => [
            'name' => 'GitLab Search', 'group' => 'Поиск username', 'platform' => 'GitLab', 'eval' => 'gitlab_search',
            'request' => static fn(string $u): string => 'https://gitlab.com/api/v4/users?search=' . rawurlencode($u) . '&per_page=20',
        ],
        'bluesky_search' => [
            'name' => 'Bluesky Search', 'group' => 'Поиск username', 'platform' => 'Bluesky', 'eval' => 'bluesky_search',
            'request' => static fn(string $u): string => 'https://public.api.bsky.app/xrpc/app.bsky.actor.searchActors?q=' . rawurlencode($u) . '&limit=25',
        ],
        'mastodon_search' => [
            'name' => 'Mastodon Search', 'group' => 'Поиск username', 'platform' => 'Mastodon', 'eval' => 'mastodon_search',
            'request' => static fn(string $u): string => 'https://mastodon.social/api/v2/search?q=' . rawurlencode($u) . '&type=accounts&limit=10',
        ],
    ];
}

function dossier_similarity(string $a, string $b): float {
    $a = dossier_lower(trim($a));
    $b = dossier_lower(trim($b));
    if ($a === '' || $b === '') return 0.0;
    if ($a === $b) return 1.0;
    $norm = static function (string $value): string {
        $value = preg_replace('/[^a-z0-9а-яё]+/u', '', dossier_lower($value)) ?? '';
        return $value;
    };
    $na = $norm($a); $nb = $norm($b);
    if ($na !== '' && $na === $nb) return 0.97;
    $max = max(strlen($na), strlen($nb));
    if ($max === 0) return 0.0;
    $lev = levenshtein($na, $nb);
    $sim = 1.0 - ($lev / $max);
    if ($na !== '' && $nb !== '' && (str_starts_with($na, $nb) || str_starts_with($nb, $na))) {
        $sim = max($sim, 0.78);
    }
    return max(0.0, min(1.0, $sim));
}

function dossier_text_similarity(string $a, string $b): float {
    $tokens = static function (string $text): array {
        $text = dossier_lower($text);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['the','and','for','with','from','this','that','и','в','на','с','по','для','от','до','не','или','как','это','the'];
        $out = [];
        foreach ($parts as $part) {
            if (strlen($part) < 3) continue;
            if (in_array($part, $stop, true)) continue;
            $out[$part] = true;
        }
        return array_keys($out);
    };
    $ta = $tokens($a); $tb = $tokens($b);
    if (!$ta || !$tb) return 0.0;
    $inter = count(array_intersect($ta, $tb));
    $union = count(array_unique(array_merge($ta, $tb)));
    return $union > 0 ? $inter / $union : 0.0;
}

function dossier_domain_of(?string $url): string {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
    $host = parse_url($url, PHP_URL_HOST);
    return is_string($host) ? strtolower(preg_replace('/^www\./', '', $host) ?? $host) : '';
}

function dossier_build_similar(array $records, array $variantResults, array $searchResults, string $target): array {
    $similar = [];
    $seen = [];
    foreach ($records as $record) {
        $key = strtolower((string)$record['platform_id']) . '|' . strtolower((string)$record['username']);
        $seen[$key] = true;
    }
    foreach ($variantResults as $item) {
        if (!is_array($item)) continue;
        $key = strtolower((string)($item['platform_id'] ?? '')) . '|' . strtolower((string)($item['username'] ?? ''));
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $similar[] = $item;
    }
    foreach ($searchResults as $item) {
        if (!is_array($item)) continue;
        $key = strtolower((string)($item['platform_id'] ?? '')) . '|' . strtolower((string)($item['username'] ?? ''));
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $similar[] = $item;
    }
    foreach ($similar as &$item) {
        $item['similarity'] = (int)round(max(0.0, min(1.0, (float)($item['similarity'] ?? dossier_similarity((string)($item['username'] ?? ''), $target)))) * 100);
        if (!isset($item['reason']) || $item['reason'] === '') {
            $item['reason'] = 'Близкое написание username.';
        }
    }
    unset($item);
    usort($similar, static fn(array $a, array $b): int => ($b['similarity'] ?? 0) <=> ($a['similarity'] ?? 0));
    return array_slice($similar, 0, 30);
}

/* -------------------------------------------------------------------------
 * Сравнение профилей
 * ---------------------------------------------------------------------- */

function dossier_build_comparison(array $records, array $similar, string $target): array {
    $profiles = [];
    $add = static function (array $item) use (&$profiles): void {
        $url = (string)($item['url'] ?? '');
        if ($url === '' || !preg_match('~^https?://~i', $url)) return;
        $username = (string)($item['username'] ?? '');
        if ($username === '') return;
        $key = strtolower((string)($item['platform_id'] ?? $item['platform'] ?? '')) . '|' . strtolower($username);
        if (isset($profiles[$key])) return;
        $profiles[$key] = [
            'id' => $key,
            'platform_id' => (string)($item['platform_id'] ?? ''),
            'platform' => (string)($item['platform'] ?? ''),
            'username' => $username,
            'display_name' => (string)($item['display_name'] ?? $username),
            'url' => $url,
            'avatar' => (string)($item['avatar'] ?? ''),
            'bio' => (string)($item['bio'] ?? ''),
            'website' => (string)($item['website'] ?? ''),
            'location' => (string)($item['location'] ?? ''),
            'category' => (string)($item['category'] ?? 'probable'),
            'similarity' => (int)($item['similarity'] ?? 0),
            'match_score' => 0,
            'signals' => [],
        ];
    };
    foreach ($records as $record) {
        if (!in_array((string)($record['category'] ?? ''), ['confirmed', 'probable'], true)) continue;
        $add($record);
    }
    foreach ($similar as $item) {
        if (!in_array((string)($item['category'] ?? ''), ['confirmed', 'probable'], true)) continue;
        $add($item);
    }
    $profiles = array_values($profiles);

    foreach ($profiles as &$profile) {
        $uSim = dossier_similarity($profile['username'], $target);
        $nameSim = dossier_text_similarity($profile['display_name'], $target);
        $score = 0.0;
        $signals = [];
        if ($uSim >= 0.999) { $score += 0.72; $signals[] = 'username совпадает точно'; }
        elseif ($uSim >= 0.75) { $score += 0.55; $signals[] = 'username почти совпадает'; }
        elseif ($uSim >= 0.5) { $score += 0.32; $signals[] = 'username частично совпадает'; }
        if ($nameSim > 0) { $score += min(0.18, $nameSim * 0.25); $signals[] = 'имя профиля перекликается с запросом'; }
        if ($profile['bio'] !== '') { $score += 0.05; $signals[] = 'есть публичное описание'; }
        if ($profile['avatar'] !== '') { $score += 0.03; }
        if ($profile['category'] === 'confirmed') { $score += 0.02; }
        $profile['match_score'] = (int)round(min(1.0, $score) * 100);
        $profile['signals'] = $signals;
    }
    unset($profile);

    $pairs = [];
    $count = count($profiles);
    for ($i = 0; $i < $count; $i++) {
        for ($j = $i + 1; $j < $count; $j++) {
            $a = $profiles[$i]; $b = $profiles[$j];
            $uSim = dossier_similarity($a['username'], $b['username']);
            $nameSim = dossier_text_similarity($a['display_name'], $b['display_name']);
            $bioSim = dossier_text_similarity($a['bio'], $b['bio']);
            $sameAvatar = $a['avatar'] !== '' && $a['avatar'] === $b['avatar'];
            $cross = false;
            $aDomain = dossier_domain_of($a['website']);
            $bDomain = dossier_domain_of($b['website']);
            if ($aDomain !== '' && $bDomain !== '' && $aDomain === $bDomain) $cross = true;
            foreach ([[$a, $b], [$b, $a]] as $pairLinks) {
                $bio = dossier_lower($pairLinks[0]['bio'] . ' ' . $pairLinks[0]['website']);
                if ($bio !== '' && strpos($bio, dossier_lower($pairLinks[1]['username'])) !== false) $cross = true;
            }
            $score = 0.35 * $uSim + 0.25 * $nameSim + 0.15 * $bioSim + ($sameAvatar ? 0.15 : 0) + ($cross ? 0.10 : 0);
            $matched = [];
            if ($uSim >= 0.97) $matched[] = 'одинаковый username';
            elseif ($uSim >= 0.7) $matched[] = 'похожий username';
            if ($nameSim >= 0.45) $matched[] = 'совпадающие слова в имени';
            if ($bioSim >= 0.35) $matched[] = 'пересечение описаний';
            if ($sameAvatar) $matched[] = 'одинаковый аватар';
            if ($cross) $matched[] = 'взаимные ссылки/общий домен';
            if (!$matched) continue;
            $pairs[] = [
                'a' => $a['platform'] . ' · ' . $a['username'],
                'b' => $b['platform'] . ' · ' . $b['username'],
                'a_id' => $a['id'],
                'b_id' => $b['id'],
                'score' => (int)round(min(1.0, $score) * 100),
                'matched' => $matched,
                'verdict' => $score >= 0.7 ? 'высокое сходство' : ($score >= 0.45 ? 'умеренное сходство' : 'слабое сходство'),
            ];
        }
    }
    usort($pairs, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $pairs = array_slice($pairs, 0, 20);

    // Кластеры: объединяем пары с высоким сходством.
    $parent = [];
    $find = static function (string $x) use (&$parent, &$find): string {
        if (!isset($parent[$x])) $parent[$x] = $x;
        if ($parent[$x] !== $x) $parent[$x] = $find($parent[$x]);
        return $parent[$x];
    };
    $union = static function (string $a, string $b) use (&$parent, $find): void {
        $ra = $find($a); $rb = $find($b);
        if ($ra !== $rb) $parent[$rb] = $ra;
    };
    foreach ($pairs as $pair) {
        if ((int)$pair['score'] >= 65) $union((string)$pair['a_id'], (string)$pair['b_id']);
    }
    $groups = [];
    foreach ($profiles as $profile) {
        $root = $find((string)$profile['id']);
        $groups[$root][] = $profile;
    }
    $clusters = [];
    $clusterIndex = 0;
    foreach ($groups as $members) {
        if (count($members) < 2) continue;
        $clusterIndex++;
        $scores = [];
        foreach ($pairs as $pair) {
            if (in_array($pair['a_id'], array_column($members, 'id'), true) && in_array($pair['b_id'], array_column($members, 'id'), true)) {
                $scores[] = (int)$pair['score'];
            }
        }
        $clusters[] = [
            'id' => 'C' . $clusterIndex,
            'members' => array_map(static fn(array $m): array => ['platform' => $m['platform'], 'username' => $m['username'], 'url' => $m['url']], $members),
            'score' => $scores ? (int)round(array_sum($scores) / count($scores)) : 0,
            'note' => 'Совокупность косвенных признаков. Не является доказательством тождества.',
        ];
    }
    usort($clusters, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

    $best = $profiles ? max(array_column($profiles, 'match_score')) : 0;
    $conclusion = $profiles
        ? 'Сравнено публичных профилей: ' . count($profiles) . '. Максимальное совпадение с запросом: ' . $best . '%. Найдено устойчивых групп сходства: ' . count($clusters) . '. Совокупность признаков помогает выбрать направление проверки, но не устанавливает личность.'
        : 'Для сравнения недостаточно публичных профилей.';

    usort($profiles, static fn(array $a, array $b): int => $b['match_score'] <=> $a['match_score']);
    return [
        'profiles' => $profiles,
        'pairs' => $pairs,
        'clusters' => $clusters,
        'conclusion' => $conclusion,
    ];
}

/* -------------------------------------------------------------------------
 * Основной сбор досье
 * ---------------------------------------------------------------------- */

function dossier_cache_ttl(): int {
    $value = (int)(getenv('DOSSIER_CACHE_TTL') ?: 21600);
    return $value > 0 ? $value : 21600;
}

function dossier_cache_get(string $key): ?array {
    $dir = __DIR__ . '/../data/dossier_cache';
    if (!is_dir($dir)) return null;
    $file = $dir . '/' . sha1($key) . '.json';
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if (!is_string($raw)) return null;
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || (int)($decoded['expires'] ?? 0) < time()) {
        @unlink($file);
        return null;
    }
    return is_array($decoded['value'] ?? null) ? $decoded['value'] : null;
}

function dossier_cache_set(string $key, array $value): void {
    $dir = __DIR__ . '/../data/dossier_cache';
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) return;
    $file = $dir . '/' . sha1($key) . '.json';
    $payload = json_encode(['expires' => time() + dossier_cache_ttl(), 'value' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) return;
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $payload) !== false) {
        @chmod($tmp, 0600);
        @rename($tmp, $file);
    }
    @unlink($tmp);
}

/**
 * @return array{records:array,similar:array,sources:array,notes:array,limitations:array,summary:array,duration_ms:int}
 */
function dossier_collect_username(string $target, array $options = []): array {
    $started = microtime(true);
    $mode = (string)($options['mode'] ?? 'full');
    $deep = $mode !== 'exact';
    $platforms = dossier_platforms();
    $variants = $deep ? dossier_username_variants($target, 4) : [];
    $variantPlatforms = ['github', 'gitlab', 'telegram', 'vk', 'reddit', 'tiktok', 'youtube', 'steam', 'habr'];
    $requests = [];
    $cached = [];
    $cacheable = [];

    foreach ($platforms as $id => $platform) {
        if (!empty($platform['blocked'])) continue;
        $key = 'p:' . $id . ':' . strtolower($target);
        $hit = dossier_cache_get($key);
        if (is_array($hit)) {
            $hit['from_cache'] = true;
            $cached[$id] = $hit;
            continue;
        }
        $url = isset($platform['request']) && is_callable($platform['request']) ? (string)$platform['request']($target) : '';
        if ($url === '') continue;
        $headers = [];
        if ($id === 'github' && getenv('DOSSIER_GITHUB_TOKEN')) {
            $headers[] = 'Authorization: Bearer ' . (string)getenv('DOSSIER_GITHUB_TOKEN');
        }
        $requests['p:' . $id] = ['url' => $url, 'headers' => $headers];
        $cacheable['p:' . $id] = $key;
    }

    foreach ($variants as $index => $variant) {
        foreach ($variantPlatforms as $id) {
            if (!isset($platforms[$id])) continue;
            $platform = $platforms[$id];
            $key = 'p:' . $id . ':' . strtolower($variant['username']);
            $hit = dossier_cache_get($key);
            if (is_array($hit)) {
                $hit['from_cache'] = true;
                $cached['v' . $index . ':' . $id] = $hit;
                continue;
            }
            $url = isset($platform['request']) && is_callable($platform['request']) ? (string)$platform['request']($variant['username']) : '';
            if ($url === '') continue;
            $requests['v' . $index . ':' . $id] = ['url' => $url];
            $cacheable['v' . $index . ':' . $id] = $key;
        }
    }

    $searchSources = dossier_search_sources();
    foreach ($searchSources as $id => $source) {
        $key = 's:' . $id . ':' . strtolower($target);
        $hit = dossier_cache_get($key);
        if (is_array($hit)) {
            $hit['from_cache'] = true;
            $cached['s:' . $id] = $hit;
            continue;
        }
        $requests['s:' . $id] = ['url' => (string)$source['request']($target)];
        $cacheable['s:' . $id] = $key;
    }

    $responses = dossier_http_multi($requests, 24, 6, 22.0);
    $checkedAt = dossier_now_utc();
    $checkedLocal = dossier_local($checkedAt);

    $records = [];
    $sources = [];
    $variantRecords = [];
    $searchSimilar = [];

    foreach ($platforms as $id => $platform) {
        if (!empty($platform['blocked'])) {
            $record = dossier_record_base($id, $target, 'unchecked', [
                'evidence' => (string)($platform['blocked_reason'] ?? 'Автоматическая проверка недоступна.'),
                'note' => 'Платформа ограничивает автоматический доступ; требуется ручная проверка.',
                'checked_at' => $checkedAt,
                'checked_at_local' => $checkedLocal,
                'http_code' => 0,
            ]);
            $record['method'] = 'manual';
            $records[] = $record;
            $sources[] = [
                'source' => $record['platform'],
                'platform' => $record['platform'],
                'method' => 'Ручная проверка',
                'url' => $record['url'],
                'checked_at' => $checkedAt,
                'checked_at_local' => $checkedLocal,
                'http_code' => 0,
                'status' => 'unchecked',
                'note' => $record['evidence'],
            ];
            continue;
        }
        if (isset($cached[$id])) {
            $record = $cached[$id];
            $record['checked_at'] = $checkedAt;
            $record['checked_at_local'] = $checkedLocal;
            $record['from_cache'] = true;
            $records[] = $record;
            $sources[] = [
                'source' => $record['platform'],
                'platform' => $record['platform'],
                'method' => $record['method'] === 'official_api' ? 'Официальный API' : 'Публичная страница',
                'url' => $record['source_url'],
                'checked_at' => $checkedAt,
                'checked_at_local' => $checkedLocal,
                'http_code' => (int)$record['http_code'],
                'status' => $record['category'],
                'note' => $record['evidence'],
            ];
            continue;
        }
        $response = $responses['p:' . $id] ?? null;
        if (!is_array($response)) continue;
        $evaluated = dossier_evaluate_platform($id, $target, $response);
        $record = $evaluated['record'];
        $record['checked_at'] = $checkedAt;
        $record['checked_at_local'] = $checkedLocal;
        $records[] = $record;
        if (in_array($record['category'], ['confirmed', 'probable', 'not_found'], true) && !empty($cacheable['p:' . $id])) {
            dossier_cache_set($cacheable['p:' . $id], $record);
        }
        $sources[] = [
            'source' => $record['platform'],
            'platform' => $record['platform'],
            'method' => $record['method'] === 'official_api' ? 'Официальный API' : 'Публичная страница',
            'url' => $record['source_url'],
            'checked_at' => $checkedAt,
            'checked_at_local' => $checkedLocal,
            'http_code' => (int)$record['http_code'],
            'status' => $record['category'],
            'note' => $record['evidence'],
        ];
    }

    foreach ($variants as $index => $variant) {
        foreach ($variantPlatforms as $id) {
            if (!isset($platforms[$id])) continue;
            $cacheKey = 'v' . $index . ':' . $id;
            if (isset($cached[$cacheKey])) {
                $record = $cached[$cacheKey];
                $record['checked_at'] = $checkedAt;
                $record['checked_at_local'] = $checkedLocal;
                $record['from_cache'] = true;
            } else {
                $response = $responses[$cacheKey] ?? null;
                if (!is_array($response)) continue;
                $record = dossier_evaluate_platform($id, $variant['username'], $response)['record'];
                $record['checked_at'] = $checkedAt;
                $record['checked_at_local'] = $checkedLocal;
                if (in_array($record['category'], ['confirmed', 'probable', 'not_found'], true) && !empty($cacheable[$cacheKey])) {
                    dossier_cache_set($cacheable[$cacheKey], $record);
                }
            }
            if (!in_array($record['category'], ['confirmed', 'probable'], true)) continue;
            $record['similarity'] = $variant['similarity'] / 100;
            $record['reason'] = 'Вариант написания: ' . $variant['reason'] . '.';
            $record['variant_of'] = $target;
            $variantRecords[] = $record;
            $sources[] = [
                'source' => $record['platform'] . ' (вариант)',
                'platform' => $record['platform'],
                'method' => $record['method'] === 'official_api' ? 'Официальный API' : 'Публичная страница',
                'url' => $record['source_url'],
                'checked_at' => $checkedAt,
                'checked_at_local' => $checkedLocal,
                'http_code' => (int)$record['http_code'],
                'status' => $record['category'],
                'note' => 'Проверен вариант username «' . $variant['username'] . '»: ' . $record['evidence'],
            ];
        }
    }

    foreach ($searchSources as $id => $source) {
        $cacheKey = 's:' . $id;
        if (isset($cached[$cacheKey])) {
            $response = ['status' => 200, 'body' => '', 'error' => '', 'url' => '', 'from_cache' => true];
            $items = is_array($cached[$cacheKey]['items'] ?? null) ? $cached[$cacheKey]['items'] : [];
        } else {
            $response = $responses[$cacheKey] ?? null;
            if (!is_array($response)) continue;
            $items = dossier_evaluate_search($id, $target, $response);
            if ($items) dossier_cache_set($cacheable[$cacheKey], ['items' => $items]);
        }
        $sources[] = [
            'source' => $source['name'],
            'platform' => $source['platform'],
            'method' => 'Поисковый API',
            'url' => (string)$source['request']($target),
            'checked_at' => $checkedAt,
            'checked_at_local' => $checkedLocal,
            'http_code' => (int)($response['status'] ?? 0),
            'status' => $items ? 'probable' : 'not_found',
            'note' => $items ? 'Найдено кандидатов: ' . count($items) : 'Поисковый API не вернул близких совпадений.',
        ];
        foreach ($items as $item) $searchSimilar[] = $item;
    }

    $similar = dossier_build_similar($records, $variantRecords, $searchSimilar, $target);
    $comparison = dossier_build_comparison($records, $similar, $target);

    $counts = ['confirmed' => 0, 'probable' => 0, 'not_found' => 0, 'unchecked' => 0];
    foreach ($records as $record) {
        $category = (string)$record['category'];
        if (isset($counts[$category])) $counts[$category]++;
    }
    $sources = dossier_dedupe_sources($sources);
    $summary = [
        'total' => count($records),
        'confirmed' => $counts['confirmed'],
        'probable' => $counts['probable'],
        'not_found' => $counts['not_found'],
        'unchecked' => $counts['unchecked'],
        'platforms_checked' => count($platforms),
        'platforms_responded' => count($records),
        'sources' => count($sources),
        'similar' => count($similar),
        'comparison_profiles' => count($comparison['profiles']),
        'comparison_groups' => count($comparison['clusters']),
        'variants_checked' => count($variants),
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
    ];

    $notes = [
        'Проверка выполнена по публичным страницам и официальным публичным API. Закрытые и платные источники не использовались.',
        'Совпадение username не устанавливает личность. Для вывода о тождестве требуется независимое подтверждение.',
        'Категория «Не найдено» означает отсутствие ответа источника на момент проверки и не доказывает отсутствие аккаунта.',
        'Платформы с капчей, входом или антибот-защитой отнесены в «Не удалось проверить» и требуют ручной проверки.',
        'Время проверки указано в часовом поясе ' . dossier_tz()->getName() . '.',
    ];
    $limitations = [
        'Не используются обходы авторизации, закрытые базы, утечки и скрытый сбор данных.',
        'Публичные API имеют лимиты запросов; часть результатов может быть получена из кэша.',
        'Отображаемые имя, описание и аватар принадлежат публичной странице и могут быть недостоверными.',
    ];

    $categories = ['confirmed' => [], 'probable' => [], 'not_found' => [], 'unchecked' => []];
    foreach ($records as $record) {
        $category = (string)$record['category'];
        if (isset($categories[$category])) $categories[$category][] = $record;
    }

    return [
        'records' => $records,
        'categories' => $categories,
        'similar' => $similar,
        'comparison' => $comparison,
        'sources' => $sources,
        'notes' => $notes,
        'limitations' => $limitations,
        'summary' => $summary,
        'variants' => array_map(static fn(array $v): string => (string)$v['username'], $variants),
        'duration_ms' => $summary['duration_ms'],
    ];
}

function dossier_evaluate_search(string $id, string $target, array $response): array {
    if ((int)($response['status'] ?? 0) < 200 || (int)($response['status'] ?? 0) >= 300) return [];
    $json = dossier_json($response);
    if (!is_array($json)) return [];
    $items = [];
    $targetLower = strtolower($target);
    if ($id === 'github_search') {
        foreach ((array)($json['items'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $login = (string)($item['login'] ?? '');
            $sim = dossier_similarity($login, $target);
            if ($login === '' || strcasecmp($login, $target) === 0 || $sim < 0.55) continue;
            $items[] = dossier_record_base('github', $login, 'probable', [
                'display_name' => $login,
                'url' => dossier_valid_https($item['html_url'] ?? '') ?: 'https://github.com/' . rawurlencode($login),
                'source_url' => 'https://api.github.com/search/users?q=' . rawurlencode($target) . '+in:login',
                'method' => 'search_api',
                'similarity' => $sim,
                'reason' => 'Поисковый API GitHub нашёл близкий login.',
                'avatar' => dossier_valid_https($item['avatar_url'] ?? ''),
                'confidence' => 55,
            ]);
        }
    } elseif ($id === 'gitlab_search') {
        foreach ((array)$json as $item) {
            if (!is_array($item)) continue;
            $login = (string)($item['username'] ?? '');
            $sim = dossier_similarity($login, $target);
            if ($login === '' || strcasecmp($login, $target) === 0 || $sim < 0.55) continue;
            $items[] = dossier_record_base('gitlab', $login, 'probable', [
                'display_name' => dossier_clean((string)($item['name'] ?? $login), 160),
                'url' => dossier_valid_https($item['web_url'] ?? '') ?: 'https://gitlab.com/' . rawurlencode($login),
                'source_url' => 'https://gitlab.com/api/v4/users?search=' . rawurlencode($target),
                'method' => 'search_api',
                'similarity' => $sim,
                'reason' => 'Поисковый API GitLab нашёл близкий username.',
                'avatar' => dossier_valid_https($item['avatar_url'] ?? ''),
                'confidence' => 55,
            ]);
        }
    } elseif ($id === 'bluesky_search') {
        foreach ((array)($json['actors'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $handle = (string)($item['handle'] ?? '');
            $local = explode('.', $handle)[0] ?? '';
            $sim = dossier_similarity($local, $target);
            if ($local === '' || $sim < 0.55) continue;
            $items[] = dossier_record_base('bluesky', $local, 'probable', [
                'display_name' => dossier_clean((string)($item['displayName'] ?? $handle), 160),
                'url' => 'https://bsky.app/profile/' . rawurlencode($handle),
                'source_url' => 'https://public.api.bsky.app/xrpc/app.bsky.actor.searchActors?q=' . rawurlencode($target),
                'method' => 'search_api',
                'similarity' => $sim,
                'reason' => 'Поиск Bluesky нашёл близкий handle.',
                'avatar' => dossier_valid_https($item['avatar'] ?? ''),
                'bio' => dossier_clean((string)($item['description'] ?? ''), 400),
                'confidence' => 55,
            ]);
        }
    } elseif ($id === 'mastodon_search') {
        foreach ((array)($json['accounts'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $login = (string)($item['username'] ?? '');
            $sim = dossier_similarity($login, $target);
            if ($login === '' || strcasecmp($login, $target) === 0 || $sim < 0.55) continue;
            $items[] = dossier_record_base('mastodon', $login, 'probable', [
                'display_name' => dossier_clean((string)($item['display_name'] ?? $login), 160),
                'url' => dossier_valid_https($item['url'] ?? '') ?: 'https://mastodon.social/@' . rawurlencode($login),
                'source_url' => 'https://mastodon.social/api/v2/search?q=' . rawurlencode($target),
                'method' => 'search_api',
                'similarity' => $sim,
                'reason' => 'Поиск Mastodon нашёл близкий username.',
                'avatar' => dossier_valid_https($item['avatar'] ?? ''),
                'bio' => dossier_clean((string)($item['note'] ?? ''), 400),
                'confidence' => 55,
            ]);
        }
    }
    usort($items, static fn(array $a, array $b): int => ($b['similarity'] ?? 0) <=> ($a['similarity'] ?? 0));
    return array_slice($items, 0, 15);
}

function dossier_dedupe_sources(array $sources): array {
    $seen = [];
    $out = [];
    foreach ($sources as $source) {
        $url = (string)($source['url'] ?? '');
        $key = $url !== '' ? $url : (string)($source['source'] ?? '') . '|' . (string)($source['platform'] ?? '');
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $source['n'] = count($out) + 1;
        $out[] = $source;
    }
    return $out;
}

/* -------------------------------------------------------------------------
 * Домен / Hunter (сохранение существующего поведения)
 * ---------------------------------------------------------------------- */

function dossier_collect_domain(string $domain): array {
    $started = microtime(true);
    $domain = strtolower(rtrim(trim($domain), '.'));
    $records = [];
    $sources = [];
    $checkedAt = dossier_now_utc();
    $checkedLocal = dossier_local($checkedAt);

    $types = [
        'A' => ['label' => 'A/AAAA', 'title' => 'IP-адреса'],
        'MX' => ['label' => 'MX', 'title' => 'Почтовые серверы'],
        'TXT' => ['label' => 'TXT', 'title' => 'Текстовые записи'],
        'NS' => ['label' => 'NS', 'title' => 'DNS-серверы'],
        'CNAME' => ['label' => 'CNAME', 'title' => 'Каноническое имя'],
    ];
    foreach ($types as $type => $meta) {
        $rows = [];
        try {
            if (function_exists('dns_get_record')) {
                $flags = $type === 'A' ? DNS_A | DNS_AAAA : constant('DNS_' . $type);
                $rows = dns_get_record($domain, $flags) ?: [];
            }
        } catch (Throwable $e) {
            $rows = [];
        }
        $fields = [];
        if ($type === 'A') {
            $ips = [];
            foreach ($rows as $row) {
                if (!empty($row['ip'])) $ips[] = $row['ip'];
                if (!empty($row['ipv6'])) $ips[] = $row['ipv6'];
            }
            $fields['IP-адреса'] = $ips ? implode(', ', $ips) : 'Не обнаружены';
        } elseif ($type === 'MX') {
            $mx = [];
            foreach ($rows as $row) $mx[] = (string)($row['target'] ?? '');
            $fields['MX-серверы'] = implode(', ', array_filter($mx)) ?: 'Не обнаружены';
        } elseif ($type === 'TXT') {
            $txt = [];
            foreach ($rows as $row) $txt[] = dossier_clean((string)($row['txt'] ?? ''), 250);
            $fields['TXT'] = implode('; ', array_filter($txt)) ?: 'Не обнаружены';
        } elseif ($type === 'NS') {
            $ns = [];
            foreach ($rows as $row) $ns[] = (string)($row['target'] ?? '');
            $fields['DNS-серверы'] = implode(', ', array_filter($ns)) ?: 'Не обнаружены';
        } else {
            $cn = [];
            foreach ($rows as $row) $cn[] = (string)($row['target'] ?? '');
            $fields['CNAME'] = implode(', ', array_filter($cn)) ?: 'Не обнаружены';
        }
        $found = !empty($rows);
        $records[] = dossier_record_base('dns', $domain, $found ? 'confirmed' : 'not_found', [
            'platform' => 'DNS',
            'group' => 'Инфраструктура',
            'display_name' => $meta['title'] . ' · ' . $domain,
            'url' => 'https://dns.google/resolve?name=' . rawurlencode($domain) . '&type=' . rawurlencode($type),
            'source_url' => 'https://dns.google/resolve?name=' . rawurlencode($domain) . '&type=' . rawurlencode($type),
            'method' => 'dns',
            'http_code' => 0,
            'confidence' => $found ? 100 : 0,
            'evidence' => $found ? 'Публичные DNS-записи получены.' : 'Записи не обнаружены.',
            'fields' => $fields,
            'checked_at' => $checkedAt,
            'checked_at_local' => $checkedLocal,
        ]);
        $sources[] = [
            'source' => 'DNS ' . $meta['label'],
            'platform' => 'DNS',
            'method' => 'DNS-запрос',
            'url' => 'https://dns.google/resolve?name=' . rawurlencode($domain) . '&type=' . rawurlencode($type),
            'checked_at' => $checkedAt,
            'checked_at_local' => $checkedLocal,
            'http_code' => 0,
            'status' => $found ? 'confirmed' : 'not_found',
            'note' => $found ? 'Получены записи ' . $meta['label'] . '.' : 'Записи не обнаружены.',
        ];
    }

    $counts = ['confirmed' => 0, 'probable' => 0, 'not_found' => 0, 'unchecked' => 0];
    foreach ($records as $record) $counts[(string)$record['category']]++;
    return [
        'records' => $records,
        'categories' => [
            'confirmed' => array_values(array_filter($records, static fn(array $r): bool => $r['category'] === 'confirmed')),
            'probable' => [],
            'not_found' => array_values(array_filter($records, static fn(array $r): bool => $r['category'] === 'not_found')),
            'unchecked' => [],
        ],
        'similar' => [],
        'comparison' => ['profiles' => [], 'pairs' => [], 'clusters' => [], 'conclusion' => 'Для технических DNS-данных сравнение профилей не применяется.'],
        'sources' => dossier_dedupe_sources($sources),
        'notes' => ['DNS-записи описывают инфраструктуру домена, а не владельца.', 'Значения DNS могут меняться; время проверки указано в источниках.'],
        'limitations' => ['DNS-данные не являются сведениями о личности.'],
        'summary' => [
            'total' => count($records), 'confirmed' => $counts['confirmed'], 'probable' => 0,
            'not_found' => $counts['not_found'], 'unchecked' => 0,
            'platforms_checked' => count($types), 'platforms_responded' => count($records),
            'sources' => count($sources), 'similar' => 0, 'comparison_profiles' => 0,
            'comparison_groups' => 0, 'variants_checked' => 0,
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
        ],
        'variants' => [],
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
    ];
}

function dossier_collect_hunter(string $domain): array {
    $started = microtime(true);
    $checkedAt = dossier_now_utc();
    $checkedLocal = dossier_local($checkedAt);
    $records = [];
    $sources = [];
    $notes = [];
    $limitations = ['Результаты Hunter — деловые контакты-кандидаты; перепроверяйте актуальность и правовые основания.'];
    $key = (string)(getenv('HUNTER_API_KEY') ?: getenv('PYHUNTER_API_KEY') ?: '');
    if ($key === '') {
        $notes[] = 'Hunter/PyHunter не настроен: добавьте HUNTER_API_KEY или PYHUNTER_API_KEY в переменные окружения сервера.';
    } else {
        $url = 'https://api.hunter.io/v2/domain-search?domain=' . rawurlencode($domain) . '&api_key=' . rawurlencode($key);
        $response = dossier_http_multi(['hunter' => ['url' => $url]], 1, 12, 14.0)['hunter'] ?? null;
        $json = is_array($response) ? dossier_json($response) : null;
        if (!is_array($json) || !isset($json['data'])) {
            $notes[] = 'Hunter API не вернул данные. Проверьте ключ, квоту и доступность сервиса.';
        } else {
            $emails = is_array($json['data']['emails'] ?? null) ? $json['data']['emails'] : [];
            foreach (array_slice($emails, 0, 50) as $email) {
                if (!is_array($email)) continue;
                $value = (string)($email['value'] ?? '');
                if ($value === '') continue;
                $records[] = dossier_record_base('hunter', $value, 'probable', [
                    'platform' => 'Hunter.io', 'group' => 'Деловые контакты',
                    'display_name' => $value,
                    'url' => dossier_valid_https($email['sources'][0]['uri'] ?? '') ?: ('https://hunter.io/search/' . rawurlencode($domain)),
                    'source_url' => 'https://api.hunter.io/v2/domain-search?domain=' . rawurlencode($domain),
                    'method' => 'provider_api',
                    'http_code' => (int)($response['status'] ?? 0),
                    'confidence' => (int)($email['confidence'] ?? 55),
                    'evidence' => 'Данные провайдера Hunter.io; требуется перепроверка.',
                    'fields' => dossier_profile_fields([
                        'Email' => $value,
                        'Тип' => $email['type'] ?? '',
                        'Отдел' => $email['department'] ?? '',
                        'Должность' => $email['position'] ?? '',
                        'Уверенность' => $email['confidence'] ?? '',
                    ]),
                    'checked_at' => $checkedAt,
                    'checked_at_local' => $checkedLocal,
                ]);
            }
            $notes[] = 'Hunter возвращает публичные деловые контакты-кандидаты. Используйте их только для законной деловой коммуникации.';
        }
        $sources[] = [
            'source' => 'Hunter.io', 'platform' => 'Hunter.io', 'method' => 'Provider API',
            'url' => 'https://hunter.io/search/' . rawurlencode($domain),
            'checked_at' => $checkedAt, 'checked_at_local' => $checkedLocal,
            'http_code' => (int)($response['status'] ?? 0),
            'status' => $records ? 'probable' : 'not_found',
            'note' => $records ? 'Найдено контактов: ' . count($records) : 'Контакты не найдены.',
        ];
    }
    $categories = ['confirmed' => [], 'probable' => $records, 'not_found' => [], 'unchecked' => []];
    return [
        'records' => $records,
        'categories' => $categories,
        'similar' => [],
        'comparison' => ['profiles' => [], 'pairs' => [], 'clusters' => [], 'conclusion' => 'Сравнение профилей для email-контактов не применяется.'],
        'sources' => dossier_dedupe_sources($sources),
        'notes' => $notes,
        'limitations' => $limitations,
        'summary' => [
            'total' => count($records), 'confirmed' => 0, 'probable' => count($records),
            'not_found' => 0, 'unchecked' => 0,
            'platforms_checked' => 1, 'platforms_responded' => $sources ? 1 : 0,
            'sources' => count($sources), 'similar' => 0, 'comparison_profiles' => 0,
            'comparison_groups' => 0, 'variants_checked' => 0,
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
        ],
        'variants' => [],
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
    ];
}

/* -------------------------------------------------------------------------
 * Сборка, сохранение, загрузка
 * ---------------------------------------------------------------------- */

function dossier_build(array $collected, string $kind, string $target, array $options = []): array {
    $id = bin2hex(random_bytes(16));
    $generated = dossier_now_utc();
    $summary = $collected['summary'] ?? [];
    $categories = $collected['categories'] ?? ['confirmed' => [], 'probable' => [], 'not_found' => [], 'unchecked' => []];
    $records = $collected['records'] ?? [];
    $notes = $collected['notes'] ?? [];
    $limitations = $collected['limitations'] ?? [];
    $sources = $collected['sources'] ?? [];
    $similar = $collected['similar'] ?? [];
    $comparison = $collected['comparison'] ?? ['profiles' => [], 'pairs' => [], 'clusters' => [], 'conclusion' => ''];

    $visual = [
        'categories' => [
            ['key' => 'confirmed', 'label' => 'Подтверждено', 'count' => (int)($summary['confirmed'] ?? 0), 'color' => '#2ea043'],
            ['key' => 'probable', 'label' => 'Вероятно', 'count' => (int)($summary['probable'] ?? 0), 'color' => '#d29922'],
            ['key' => 'not_found', 'label' => 'Не найдено', 'count' => (int)($summary['not_found'] ?? 0), 'color' => '#6e7681'],
            ['key' => 'unchecked', 'label' => 'Не удалось проверить', 'count' => (int)($summary['unchecked'] ?? 0), 'color' => '#f0883e'],
        ],
        'groups' => dossier_group_stats($records),
        'top_similar' => array_map(static fn(array $item): array => [
            'platform' => $item['platform'] ?? '',
            'username' => $item['username'] ?? '',
            'similarity' => $item['similarity'] ?? 0,
        ], array_slice($similar, 0, 8)),
    ];

    $dossier = [
        'schema' => DOSSIER_SCHEMA,
        'id' => $id,
        'kind' => $kind,
        'target' => $target,
        'title' => $kind === 'username' ? 'Досье по публичным профилям' : ($kind === 'domain' ? 'Досье по инфраструктуре домена' : 'Досье по деловым контактам'),
        'generated_at' => $generated,
        'generated_at_local' => dossier_local($generated),
        'timezone' => dossier_tz()->getName(),
        'mode' => (string)($options['mode'] ?? 'full'),
        'variants' => $collected['variants'] ?? [],
        'summary' => $summary,
        'categories' => $categories,
        'records' => $records,
        'similar_profiles' => $similar,
        'comparison' => $comparison,
        'sources' => $sources,
        'notes' => $notes,
        'limitations' => $limitations,
        'visualization' => $visual,
        'meta' => [
            'app' => 'Kasparov OSINT · Casebook',
            'version' => '2.0',
            'operator' => (string)($options['operator'] ?? ''),
            'operator_id' => (int)($options['operator_id'] ?? 0),
            'method' => 'Открытые страницы и публичные API',
            'schema' => DOSSIER_SCHEMA,
        ],
    ];
    return $dossier;
}

function dossier_group_stats(array $records): array {
    $groups = [];
    foreach ($records as $record) {
        $group = (string)($record['group'] ?? 'Источник');
        if (!isset($groups[$group])) {
            $groups[$group] = ['group' => $group, 'checked' => 0, 'confirmed' => 0, 'probable' => 0, 'not_found' => 0, 'unchecked' => 0];
        }
        $groups[$group]['checked']++;
        $category = (string)($record['category'] ?? 'unchecked');
        if (isset($groups[$group][$category])) $groups[$group][$category]++;
    }
    usort($groups, static fn(array $a, array $b): int => $b['checked'] <=> $a['checked']);
    return array_values($groups);
}

function dossier_storage_dir(): string {
    $dir = (string)(getenv('DOSSIER_STORAGE_DIR') ?: (__DIR__ . '/../data/dossiers'));
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    return $dir;
}

function dossier_save(array $dossier): bool {
    $id = (string)($dossier['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) return false;
    $dir = dossier_storage_dir();
    if (!is_dir($dir)) return false;
    $json = json_encode($dossier, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($json)) return false;
    $file = $dir . '/' . $id . '.json';
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $json) === false) return false;
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

function dossier_load(string $id): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) return null;
    $file = dossier_storage_dir() . '/' . $id . '.json';
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if (!is_string($raw)) return null;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function dossier_translit(string $text): string {
    $map = ['а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'h','ц'=>'c','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya'];
    $text = strtr(dossier_lower($text), $map);
    $text = preg_replace('/[^a-z0-9._-]+/', '-', $text) ?? $text;
    return trim($text, '-_.') ?: 'dossier';
}

function dossier_pdf_filename(array $dossier): string {
    $target = dossier_translit((string)($dossier['target'] ?? 'dossier'));
    $date = date('Ymd', strtotime((string)($dossier['generated_at'] ?? 'now')) ?: time());
    return 'osint-dossier-' . dossier_cut($target, 40) . '-' . $date . '.pdf';
}
