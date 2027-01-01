<?php

namespace App\Services;

/** One message the bot sends back: text, or a picture with the text under it, and buttons to tap. */
final readonly class TelegramReply
{
    /**
     * @param  list<list<array{text: string, callback_data: string}>>|null  $buttons  Rows of buttons under the message.
     * @param  string|null  $photo  The picture's bytes, sent with the text as its caption.
     */
    public function __construct(
        public string $text,
        public ?array $buttons = null,
        public ?string $photo = null,
        public bool $html = true,
    ) {}
}
