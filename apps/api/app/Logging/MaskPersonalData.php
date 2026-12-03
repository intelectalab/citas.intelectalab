<?php

namespace App\Logging;

use App\Support\PersonalData;
use Illuminate\Log\Logger;
use Monolog\LogRecord;

class MaskPersonalData
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof \Monolog\Logger) {
            $monolog->pushProcessor(fn (LogRecord $record) => self::clean($record));
        }
    }

    public static function clean(LogRecord $record): LogRecord
    {
        $context = $record->context;

        if (isset($context['exception']) && $context['exception'] instanceof \Throwable) {
            $e = $context['exception'];
            $context['exception'] = get_class($e) . ': ' . PersonalData::exceptionMessage($e) . ' en ' . str_replace(base_path() . DIRECTORY_SEPARATOR, '', $e->getFile()) . ':' . $e->getLine();
        }

        $message = isset($record->context['exception']) && $record->context['exception'] instanceof \Throwable
            ? PersonalData::exceptionMessage($record->context['exception'])
            : PersonalData::mask($record->message);

        return $record->with(message: $message, context: PersonalData::maskDeep($context), extra: PersonalData::maskDeep($record->extra));
    }
}
