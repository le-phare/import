<?php

namespace LePhare\Import\Subscriber;

use LePhare\Import\Event\ImportValidateEvent;
use LePhare\Import\Exception\ImportException;
use LePhare\Import\ImportEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class ValidateCSVHeadersSubscriber implements EventSubscriberInterface
{
    private const MAX_HEADER_LENGTH = 1048576;

    public static function getSubscribedEvents(): array
    {
        return [
            ImportEvents::VALIDATE_SOURCE => 'onValidateSource',
        ];
    }

    public function onValidateSource(ImportValidateEvent $event): void
    {
        $config = $event->getResource()->getConfig();
        $logger = $event->getLogger();

        // Only validate CSV files with headers and validation enabled
        if ('csv' !== $config['load']['format']
            || !$config['load']['format_options']['with_header']
            || !$config['load']['format_options']['validate_headers']
        ) {
            return;
        }

        $file = $event->getFile();

        $fh = fopen($file, 'r');

        if (false === $fh) {
            throw new ImportException(sprintf('Could not open file \'%s\' to validate source', $file));
        }

        $bom = fread($fh, 3);
        if ("\xEF\xBB\xBF" != $bom) {
            fseek($fh, 0);
        }

        $fieldDelimiter = $config['load']['format_options']['field_delimiter'];
        $lineDelimiter = $config['load']['format_options']['line_delimiter'];

        // fgetcsv only splits lines on "\n" (handling "\r\n" and line breaks in quoted fields)
        if (in_array($lineDelimiter, ["\n", "\r\n"], true)) {
            $headers = fgetcsv($fh, 0, $fieldDelimiter, '"', '');
        } else {
            $line = stream_get_line($fh, self::MAX_HEADER_LENGTH, $lineDelimiter);
            $headers = false === $line ? false : str_getcsv($line, $fieldDelimiter, '"', '');
        }
        fclose($fh);

        $headers = $headers ?: [];

        $expectedHeaders = array_keys($config['load']['fields']);

        $diff = array_diff($headers, $expectedHeaders);
        if ([] !== $diff) {
            $event->setValid(false);
            $logger->warning(
                sprintf('Unexpected columns : %s - %s', $file->getBasename(), implode(', ', $diff))
            );
        }

        $diff = array_diff($expectedHeaders, $headers);
        if ([] !== $diff) {
            $event->setValid(false);
            $logger->warning(
                sprintf('Expected columns not found : %s - %s', $file->getBasename(), implode(', ', $diff))
            );
        }

        $expectedHeadersCount = count($expectedHeaders);
        $headersCount = count($headers);

        if ($headersCount !== $expectedHeadersCount) {
            $event->setValid(false);
            $logger->warning(
                sprintf('Unexpected number of columns : expected %s, got %s', $expectedHeadersCount, $headersCount)
            );
        }
    }
}
