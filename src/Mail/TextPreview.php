<?php

namespace ImapCleaner\Mail;

/** Extract only inline text from a bounded prefix. Never render or fetch HTML. */
final class TextPreview
{
    public static function extract(string $header, string $body): string
    {
        $raw = rtrim($header, "\r\n")."\r\n\r\n".$body."\r\n";
        $mime = mailparse_msg_create();
        try {
            if (!mailparse_msg_parse($mime, $raw)) {
                return '';
            }
            $html = '';
            foreach (mailparse_msg_get_structure($mime) as $part) {
                $data = mailparse_msg_get_part_data(mailparse_msg_get_part($mime, $part));
                $type = strtolower($data['content-type'] ?? 'text/plain');
                if (!in_array($type, ['text/plain', 'text/html'], true)
                    || strtolower($data['content-disposition'] ?? '') === 'attachment'
                    || isset($data['content-name']) || isset($data['disposition-filename'])) {
                    continue;
                }
                $text = substr($raw, $data['starting-pos-body'], $data['ending-pos-body'] - $data['starting-pos-body']);
                $text = match (strtolower($data['transfer-encoding'] ?? '')) {
                    'base64' => base64_decode($text, true) ?: '',
                    'quoted-printable' => quoted_printable_decode($text),
                    default => $text,
                };
                $charset = $data['charset'] ?? 'UTF-8';
                if (!mb_check_encoding($text, 'UTF-8')) {
                    try {
                        $text = mb_convert_encoding($text, 'UTF-8', $charset);
                    } catch (\ValueError) {
                        $text = mb_scrub($text);
                    }
                }
                if ($type === 'text/html') {
                    $text = preg_replace('~<(style|script|head)\b[^>]*>.*?</\1>~is', '', $text);
                    $text = html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5);
                }
                $text = trim(preg_replace('/[\s\p{C}]+/u', ' ', $text) ?? '');
                $text = mb_substr($text, 0, 480);
                if ($type === 'text/plain' && $text !== '') {
                    return $text;
                }
                $html = $html ?: $text;
            }
            return $html;
        } finally {
            mailparse_msg_free($mime);
        }
    }
}
