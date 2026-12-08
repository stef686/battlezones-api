<?php

namespace App\Notifications\Concerns;

/**
 * Mail lines are rendered as Markdown, so text a User typed (an Event name,
 * a reason) could otherwise become a link or a heading in an email signed by
 * the platform. Backslash-escaping every Markdown character keeps it literal.
 *
 * Only for lines: a subject is plain text, where the backslashes would show.
 * `<`, `>`, `&` and quotes are left alone, as Blade has already made them
 * entities, which neither Markdown nor a backslash should touch.
 */
trait EscapesMarkdown
{
    protected static function escapeMarkdown(string $text): string
    {
        return addcslashes($text, '\\`*_{}[]()#+-.!|~=');
    }
}
