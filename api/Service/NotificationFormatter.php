<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

/**
 * Pure message formatter for 1C-Connect notifications.
 *
 * The formatter receives only fields the recipient is allowed to see — the
 * caller strips a hidden direct client, an inaccessible project and all
 * financial data before calling it. It never reads the database, so the same
 * function is used for the preview in the admin UI and for the real delivery.
 */
final class NotificationFormatter
{
    private const MAX_MESSAGE_BYTES = 4096;
    private const MAX_FIELD_GRAPHEMES = 255;
    private const ALLOWED_LINES = ['client', 'task_number', 'project_number', 'project_title', 'event', 'status', 'title', 'link'];

    /**
     * @param array{
     *   task_key?:?string, task_public_id:string, title:string,
     *   client_title?:?string, client_visible?:bool,
     *   project_title?:?string, project_number?:?string, project_visible?:bool,
     *   status_title?:?string
     * } $task
     * @param array<string,mixed> $format
     * @return array{text:string,lines:array<int,string>}
     */
    public static function formatTask(array $task, array $format, bool $previousRecipient = false, ?string $eventLabel = null, ?string $link = null, bool $allowNoLink = false): array
    {
        $preset = (string)($format['preset'] ?? 'original');
        if (!in_array($preset, ['original', 'short', 'custom'], true)) {
            $preset = 'original';
        }
        $contextMode = (string)($format['context_mode'] ?? 'paired');
        if ($preset !== 'custom') {
            $contextMode = 'paired';
        }
        $labels = (bool)($format['labels'] ?? false);
        $taskNumber = self::numberLine(
            (string)($format['task_number'] ?? 'key'),
            (string)($task['task_key'] ?? ''),
            (string)$task['task_public_id']
        );
        $projectNumber = self::numberLine(
            (string)($format['project_number'] ?? 'prefix'),
            (string)($task['project_number'] ?? ''),
            (string)($task['project_public_id'] ?? '')
        );
        $link = $link ?? (string)($task['link'] ?? '');
        $link = trim($link);
        $requiredTitle = trim((string)($task['title'] ?? ''));
        if ($taskNumber === '' || $requiredTitle === '' || ($link === '' ? !$allowNoLink : !filter_var($link, FILTER_VALIDATE_URL))) {
            return ['text' => '', 'lines' => []];
        }

        $clientVisible = !empty($task['client_visible']) && trim((string)($task['client_title'] ?? '')) !== '';
        $projectVisible = !empty($task['project_visible']);
        $projectNumberVisible = $projectVisible && $projectNumber !== '';
        $projectTitleVisible = $projectVisible && trim((string)($task['project_title'] ?? '')) !== '';

        $lines = [];
        if ($preset === 'short') {
            $lines[] = ['task_number', $taskNumber];
            $lines[] = ['title', (string)$task['title']];
        } else {
            $available = $preset === 'custom'
                ? self::normalizeLines((array)($format['lines'] ?? []))
                : ($contextMode === 'paired'
                    ? ['client', 'task_number', 'project_number', 'title', 'link']
                    : ['client', 'task_number', 'project_number', 'project_title', 'title', 'link']);
            $wantsEvent = in_array('event', $available, true);
            $wantsStatus = in_array('status', $available, true);
            foreach ($available as $key) {
                switch ($key) {
                    case 'client':
                        if ($contextMode === 'paired') {
                            // In paired mode the client and project number are printed together.
                            if ($clientVisible && $projectNumberVisible) {
                                $lines[] = ['client', (string)$task['client_title']];
                            }
                        } elseif ($clientVisible) {
                            $lines[] = ['client', (string)$task['client_title']];
                        }
                        break;
                    case 'task_number':
                        $lines[] = ['task_number', $taskNumber];
                        break;
                    case 'project_number':
                        // Paired mode keeps the client and project number together: the
                        // project number is printed only together with a client.
                        if ($projectNumberVisible && ($contextMode === 'independent' || $clientVisible)) {
                            $lines[] = ['project_number', $projectNumber];
                        }
                        break;
                    case 'project_title':
                        // In paired mode a project title is shown only when
                        // the client/project pair itself is visible.
                        if ($projectTitleVisible
                            && ($contextMode === 'independent' || ($clientVisible && $projectNumberVisible))) {
                            $lines[] = ['project_title', (string)$task['project_title']];
                        }
                        break;
                    case 'event':
                        if ($eventLabel !== null && trim($eventLabel) !== '') {
                            $lines[] = ['event', $eventLabel];
                        }
                        break;
                    case 'status':
                        $status = trim((string)($task['status_title'] ?? ''));
                        if ($status !== '') {
                            $lines[] = ['status', $status];
                        }
                        break;
                    case 'title':
                        $lines[] = ['title', (string)$task['title']];
                        break;
                }
            }
            if ($preset === 'custom' && !$wantsEvent && !$wantsStatus) {
                // A custom schema still never invents content.
            }
        }

        // Always include the number and title. A link may be omitted only by an explicit caller.
        if (!self::hasLine($lines, 'task_number')) {
            $lines[] = ['task_number', $taskNumber];
        }
        if (!self::hasLine($lines, 'title')) {
            $lines[] = ['title', (string)$task['title']];
        }
        $lines = array_values(array_filter($lines, static fn(array $line): bool => !($previousRecipient && $line[0] === 'event')));
        $lines = self::dedupe($lines);
        if ($previousRecipient) {
            array_unshift($lines, ['event', $eventLabel !== null && trim($eventLabel) !== '' ? $eventLabel : 'Вы больше не исполнитель']);
        }
        $lines[] = ['link', $link];

        return self::render($lines, $labels, $preset === 'short' ? ['task_number', 'title'] : []);
    }

    /**
     * @param array{title:string, project_number?:?string, project_public_id?:?string, link:string} $project
     * @param array<string,mixed> $format
     * @return array{text:string,lines:array<int,string>}
     */
    public static function formatProject(array $project, array $format, string $eventLabel, ?string $link = null, bool $allowNoLink = false): array
    {
        $number = self::numberLine(
            (string)($format['project_number'] ?? 'prefix'),
            (string)($project['project_number'] ?? ''),
            (string)($project['project_public_id'] ?? '')
        );
        $link = trim((string)($link ?? ($project['link'] ?? '')));
        $title = trim((string)($project['title'] ?? ''));
        if ($number === '' || $title === '' || ($link === '' ? !$allowNoLink : !filter_var($link, FILTER_VALIDATE_URL))) {
            return ['text' => '', 'lines' => []];
        }
        $lines = [
            ['event', $eventLabel],
            ['project_number', $number],
            ['project_title', $title],
            ['link', $link],
        ];
        return self::render(self::dedupe($lines), (bool)($format['labels'] ?? false), []);
    }

    /** @return array<int,string> */
    private static function normalizeLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = (string)$line;
            if (in_array($line, self::ALLOWED_LINES, true) && !in_array($line, $out, true) && $line !== 'link') {
                $out[] = $line;
            }
        }
        return $out === [] ? ['task_number', 'title'] : $out;
    }

    private static function numberLine(string $mode, string $key, string $publicId): string
    {
        $key = self::clean($key);
        $publicId = self::clean($publicId);
        if ($mode === 'public_id') {
            return $publicId;
        }
        return $key !== '' ? $key : $publicId;
    }

    /** @param array<int,array{0:string,1:string}> $lines */
    private static function render(array $lines, bool $labels, array $labelSuppressed): array
    {
        $labelsMap = [
            'client' => 'Клиент: ',
            'task_number' => 'Задача: ',
            'project_number' => 'Проект: ',
            'project_title' => 'Проект: ',
            'event' => '',
            'status' => 'Статус: ',
            'title' => '',
            'link' => '',
        ];
        $entries = [];
        foreach ($lines as [$key, $value]) {
            if ($key === 'link') {
                $value = trim($value);
                if ($value === '') {
                    continue;
                }
                $entries[] = ['key' => $key, 'prefix' => '', 'value' => $value, 'shrink' => false, 'link' => true];
                continue;
            }
            $value = self::clean($value, true);
            if ($value === '') {
                continue;
            }
            $value = self::truncate($value, self::MAX_FIELD_GRAPHEMES);
            $prefix = ($labels && !in_array($key, $labelSuppressed, true)) ? ($labelsMap[$key] ?? '') : '';
            $entries[] = [
                'key' => $key,
                'prefix' => $prefix,
                'value' => $value,
                'shrink' => in_array($key, ['client', 'project_title', 'title'], true),
                'link' => false,
            ];
        }
        if ($entries === []) {
            return ['text' => '', 'lines' => []];
        }
        $assemble = static function (array $items): string {
            $parts = [];
            foreach ($items as $item) {
                $parts[] = $item['link'] ? $item['value'] : $item['prefix'] . $item['value'];
            }
            return implode("\n", $parts);
        };
        $text = $assemble($entries);
        if (strlen($text) > self::MAX_MESSAGE_BYTES) {
            // Shrink only names and titles by grapheme boundaries; required
            // identifiers, statuses, labels and the link are never cut.
            for ($guard = 0; $guard < 64 && strlen($text) > self::MAX_MESSAGE_BYTES; $guard++) {
                $best = -1;
                $bestLen = 0;
                foreach ($entries as $index => $item) {
                    if (!$item['shrink']) {
                        continue;
                    }
                    $length = function_exists('grapheme_strlen') ? (int)(grapheme_strlen($item['value']) ?? mb_strlen($item['value'], 'UTF-8')) : mb_strlen($item['value'], 'UTF-8');
                    if ($length > 1 && $length > $bestLen) {
                        $bestLen = $length;
                        $best = $index;
                    }
                }
                if ($best < 0) {
                    return ['text' => '', 'lines' => []];
                }
                $current = $entries[$best]['value'];
                $length = function_exists('grapheme_strlen') ? (int)(grapheme_strlen($current) ?? mb_strlen($current, 'UTF-8')) : mb_strlen($current, 'UTF-8');
                $target = max(1, (int)floor($length * 0.75));
                $entries[$best]['value'] = $target <= 1
                    ? (function_exists('grapheme_substr') ? (string)grapheme_substr($current, 0, 1) . '…' : mb_substr($current, 0, 1, 'UTF-8') . '…')
                    : self::truncate($current, $target);
                $text = $assemble($entries);
            }
            if (strlen($text) > self::MAX_MESSAGE_BYTES) {
                return ['text' => '', 'lines' => []];
            }
        }
        $out = [];
        foreach ($entries as $item) {
            $out[] = $item['link'] ? $item['value'] : $item['prefix'] . $item['value'];
        }
        return ['text' => $text, 'lines' => $out];
    }

    /**
     * Remove control and bidirectional control characters, normalize line
     * breaks and collapse internal whitespace inside one field.
     */
    public static function clean(string $value, bool $collapseWhitespace = false): string
    {
        $value = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{0080}-\x{009F}\x{061C}]/u', '', $value) ?? $value;
        $value = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $value) ?? $value;
        if ($collapseWhitespace) {
            $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        }
        return trim($value);
    }

    public static function truncate(string $value, int $maxGraphemes): string
    {
        if (function_exists('grapheme_strlen') && function_exists('grapheme_substr')) {
            $length = grapheme_strlen($value);
            if ($length !== null && $length > $maxGraphemes) {
                return rtrim((string)grapheme_substr($value, 0, $maxGraphemes - 1)) . '…';
            }
            return $value;
        }
        if (preg_match_all('/\X/u', $value, $clusters) && isset($clusters[0]) && count($clusters[0]) > $maxGraphemes) {
            return rtrim(implode('', array_slice($clusters[0], 0, $maxGraphemes - 1))) . '…';
        }
        if (mb_strlen($value, 'UTF-8') > $maxGraphemes) {
            return rtrim(mb_substr($value, 0, $maxGraphemes - 1, 'UTF-8')) . '…';
        }
        return $value;
    }

    public static function maxMessageBytes(): int
    {
        return self::MAX_MESSAGE_BYTES;
    }

    /** @param array<int,array{0:string,1:string}> $lines */
    private static function hasLine(array $lines, string $key): bool
    {
        foreach ($lines as $line) {
            if ($line[0] === $key) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int,array{0:string,1:string}> $lines @return array<int,array{0:string,1:string}> */
    private static function dedupe(array $lines): array
    {
        $seen = [];
        $out = [];
        foreach ($lines as $line) {
            if ($line[0] === 'link') {
                $out[] = $line;
                continue;
            }
            if (isset($seen[$line[0]])) {
                continue;
            }
            $seen[$line[0]] = true;
            $out[] = $line;
        }
        return $out;
    }
}
