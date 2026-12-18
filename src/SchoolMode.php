<?php
declare(strict_types=1);

namespace Smis;

use Smis\Http\Response;

final class SchoolMode
{
    public static function current(): string
    {
        $mode = $_GET['school_mode'] ?? 'day';
        if (!is_string($mode) || !in_array($mode, ['day', 'open'], true)) {
            Response::json(422, ['message' => 'Select a valid school mode.']);
        }
        return $mode;
    }
}
