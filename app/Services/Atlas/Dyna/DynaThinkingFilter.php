<?php

namespace App\Services\Atlas\Dyna;

/**
 * Removes <thinking>...</thinking> from streamed text. Nova inlines its reasoning in the text output, and a
 * streamed tag can arrive split across chunks ("<thi" + "nking>"), so this holds back any tail that could be
 * the start of a tag until the next chunk shows what it is.
 */
class DynaThinkingFilter
{
    private const OPEN = '<thinking>';

    private const CLOSE = '</thinking>';

    private string $buffer = '';

    private bool $inside = false;

    public function feed(string $chunk): string
    {
        $this->buffer .= $chunk;
        $out = '';

        while (true) {
            $tag = $this->inside ? self::CLOSE : self::OPEN;
            $pos = strpos($this->buffer, $tag);

            if ($pos !== false) {
                if (! $this->inside) {
                    $out .= substr($this->buffer, 0, $pos);
                }
                $this->buffer = substr($this->buffer, $pos + strlen($tag));
                $this->inside = ! $this->inside;

                continue;
            }

            $keep = $this->partialTagSuffix($this->buffer, $tag);
            if (! $this->inside) {
                $out .= substr($this->buffer, 0, strlen($this->buffer) - $keep);
            }
            $this->buffer = substr($this->buffer, strlen($this->buffer) - $keep);

            return $out;
        }
    }

    /** Whatever is left when the stream ends: held-back text that turned out not to be a tag. Thinking is dropped. */
    public function flush(): string
    {
        $rest = $this->inside ? '' : $this->buffer;
        $this->buffer = '';
        $this->inside = false;

        return $rest;
    }

    /** Length of the longest suffix of $text that is a proper prefix of $tag. */
    private function partialTagSuffix(string $text, string $tag): int
    {
        for ($len = min(strlen($tag) - 1, strlen($text)); $len > 0; $len--) {
            if (str_starts_with($tag, substr($text, -$len))) {
                return $len;
            }
        }

        return 0;
    }
}
