<?php
// Minimal Markdown renderer (no external dependencies).
// Raw HTML in the source is always escaped (XSS-safe by design).
// Supported: headings, paragraphs, bold/italic/strikethrough, inline code,
// code blocks, links, images, ul/ol lists, blockquotes, hr, tables.

function md_escape(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function md_inline(string $text): string
{
    // $text is already HTML-escaped.
    // Protect inline code spans from further processing.
    $codes = [];
    $text = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codes) {
        $codes[] = '<code>' . $m[1] . '</code>';
        return "\x00" . (count($codes) - 1) . "\x00";
    }, $text);

    // Images ![alt](src) — only http(s) or site-relative paths.
    $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', function ($m) {
        $src = $m[2];
        if (!preg_match('#^(https?://|/)#', $src)) {
            return $m[0];
        }
        return '<img src="' . $src . '" alt="' . $m[1] . '" loading="lazy">';
    }, $text);

    // Links [label](url) — only http(s), mailto, or site-relative.
    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) {
        $url = $m[2];
        if (!preg_match('~^(https?://|mailto:|/|#)~', $url)) {
            return $m[0];
        }
        $ext = preg_match('#^https?://#', $url) ? ' rel="noopener noreferrer"' : '';
        return '<a href="' . $url . '"' . $ext . '>' . $m[1] . '</a>';
    }, $text);

    $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text);
    $text = preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $text);
    $text = preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $text);
    $text = preg_replace('/~~([^~]+)~~/', '<del>$1</del>', $text);

    // Restore code spans.
    $text = preg_replace_callback('/\x00(\d+)\x00/', function ($m) use ($codes) {
        return $codes[(int)$m[1]] ?? '';
    }, $text);

    return $text;
}

function md_is_table_separator(string $line): bool
{
    return (bool)preg_match('/^\s*\|?[\s:|-]+\|?\s*$/', $line)
        && strpos($line, '-') !== false
        && strpos($line, '|') !== false;
}

function md_table_cells(string $line): array
{
    $line = trim($line);
    $line = preg_replace('/^\||\|$/', '', $line);
    return array_map('trim', explode('|', $line));
}

function render_markdown(string $md): string
{
    $md = str_replace(["\r\n", "\r"], "\n", $md);
    $lines = explode("\n", $md);
    $html = [];
    $i = 0;
    $n = count($lines);

    while ($i < $n) {
        $line = $lines[$i];

        if (trim($line) === '') {
            $i++;
            continue;
        }

        // Fenced code block
        if (preg_match('/^```(\S*)\s*$/', trim($line), $m)) {
            $lang = $m[1];
            $buf = [];
            $i++;
            while ($i < $n && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                $buf[] = $lines[$i];
                $i++;
            }
            $i++; // closing fence
            $cls = $lang !== '' ? ' class="language-' . md_escape($lang) . '"' : '';
            $html[] = '<pre><code' . $cls . '>' . md_escape(implode("\n", $buf)) . '</code></pre>';
            continue;
        }

        // Heading
        if (preg_match('/^(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
            $level = strlen($m[1]);
            $html[] = "<h{$level}>" . md_inline(md_escape($m[2])) . "</h{$level}>";
            $i++;
            continue;
        }

        // Horizontal rule
        if (preg_match('/^\s*(-{3,}|\*{3,}|_{3,})\s*$/', $line)) {
            $html[] = '<hr>';
            $i++;
            continue;
        }

        // Table: header row + separator row
        if ($i + 1 < $n && strpos($line, '|') !== false && md_is_table_separator($lines[$i + 1])) {
            $header = md_table_cells($line);
            $i += 2;
            $rows = [];
            while ($i < $n && trim($lines[$i]) !== '' && strpos($lines[$i], '|') !== false) {
                $rows[] = md_table_cells($lines[$i]);
                $i++;
            }
            $t = '<table><thead><tr>';
            foreach ($header as $c) {
                $t .= '<th>' . md_inline(md_escape($c)) . '</th>';
            }
            $t .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $t .= '<tr>';
                foreach ($header as $idx => $_) {
                    $t .= '<td>' . md_inline(md_escape($row[$idx] ?? '')) . '</td>';
                }
                $t .= '</tr>';
            }
            $t .= '</tbody></table>';
            $html[] = $t;
            continue;
        }

        // Blockquote
        if (preg_match('/^\s*>\s?/', $line)) {
            $buf = [];
            while ($i < $n && preg_match('/^\s*>\s?(.*)$/', $lines[$i], $m)) {
                $buf[] = $m[1];
                $i++;
            }
            $html[] = '<blockquote>' . render_markdown(implode("\n", $buf)) . '</blockquote>';
            continue;
        }

        // Unordered list
        if (preg_match('/^\s*[-*+]\s+/', $line)) {
            $items = [];
            while ($i < $n && preg_match('/^\s*[-*+]\s+(.*)$/', $lines[$i], $m)) {
                $items[] = $m[1];
                $i++;
            }
            $html[] = '<ul>' . implode('', array_map(
                fn($it) => '<li>' . md_inline(md_escape($it)) . '</li>',
                $items
            )) . '</ul>';
            continue;
        }

        // Ordered list
        if (preg_match('/^\s*\d+[.)]\s+/', $line)) {
            $items = [];
            while ($i < $n && preg_match('/^\s*\d+[.)]\s+(.*)$/', $lines[$i], $m)) {
                $items[] = $m[1];
                $i++;
            }
            $html[] = '<ol>' . implode('', array_map(
                fn($it) => '<li>' . md_inline(md_escape($it)) . '</li>',
                $items
            )) . '</ol>';
            continue;
        }

        // Paragraph: consume until blank line or block start
        $buf = [$line];
        $i++;
        while ($i < $n && trim($lines[$i]) !== ''
            && !preg_match('/^(#{1,6}\s|```|\s*>\s?|\s*[-*+]\s+|\s*\d+[.)]\s+)/', $lines[$i])
            && !($i + 1 < $n && strpos($lines[$i], '|') !== false && md_is_table_separator($lines[$i + 1]))) {
            $buf[] = $lines[$i];
            $i++;
        }
        $html[] = '<p>' . md_inline(md_escape(implode("\n", $buf))) . '</p>';
    }

    return implode("\n", $html);
}
