<?php

namespace Bref\LaravelBridge\Http;

use Symfony\Component\HttpFoundation\Response;

/**
 * Lambda gets the whole body of a response at once.
 *
 * @internal
 */
final class ResponseBuffer
{
    /**
     * Run what produces the content of a response that prints it itself (StreamedResponse callbacks,
     * BinaryFileResponse files...) and return a response holding that content.
     */
    public static function buffer(Response $response): Response
    {
        if ($response->getContent() !== false) {
            return $response;
        }

        $content = '';
        $level = ob_get_level();
        // A callback keeps what is flushed too (e.g. by ob_flush() in Laravel's streams of generators)
        ob_start(function (string $buffer) use (&$content): string {
            $content .= $buffer;

            return '';
        });
        try {
            $response->sendContent();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_flush();
            }
        }

        $buffered = new Response($content, $response->getStatusCode());
        $buffered->headers = clone $response->headers;

        return $buffered;
    }
}
