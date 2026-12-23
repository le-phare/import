<?php

namespace LePhare\Import\Tests\Subscriber;

use Doctrine\Common\Collections\ArrayCollection;
use LePhare\Import\Event\ImportValidateEvent;
use LePhare\Import\ImportResource;
use LePhare\Import\Subscriber\ValidateCSVHeadersSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @covers \LePhare\Import\Subscriber\ValidateCSVHeadersSubscriber
 *
 * @internal
 */
class ValidateCSVHeadersSubscriberTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'lephare_import_headers');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    /**
     * @dataProvider validFileProvider
     */
    public function testValidHeaders(string $lineDelimiter, string $content): void
    {
        $this->assertTrue($this->validate($lineDelimiter, $content));
    }

    public function validFileProvider(): iterable
    {
        yield 'LF' => ["\n", "id;name\n1;Jane\n"];
        yield 'CR' => ["\r", "id;name\r1;Jane\r"];
        yield 'CRLF configured as CRLF' => ["\r\n", "id;name\r\n1;Jane\r\n"];
        yield 'CRLF configured as LF' => ["\n", "id;name\r\n1;Jane\r\n"];
        yield 'LF configured as CRLF' => ["\r\n", "id;name\n1;Jane\n"];
        yield 'CR with CRLF line endings' => ["\r", "id;name\r\n1;Jane\r\n"];
        yield 'BOM' => ["\n", "\xEF\xBB\xBFid;name\n1;Jane\n"];
        yield 'header only' => ["\r", 'id;name'];
    }

    /**
     * @dataProvider invalidFileProvider
     */
    public function testInvalidHeaders(string $lineDelimiter, string $content): void
    {
        $this->assertFalse($this->validate($lineDelimiter, $content));
    }

    public function invalidFileProvider(): iterable
    {
        yield 'unexpected column' => ["\n", "id;name;age\n1;Jane;30\n"];
        yield 'missing column' => ["\r", "id\r1\r"];
        yield 'empty file' => ["\n", ''];
    }

    private function validate(string $lineDelimiter, string $content): bool
    {
        file_put_contents($this->file, $content);

        $resource = new ImportResource('people', [
            'load' => [
                'format' => 'csv',
                'fields' => ['id' => 'integer', 'name' => 'string'],
                'format_options' => [
                    'field_delimiter' => ';',
                    'line_delimiter' => $lineDelimiter,
                    'with_header' => true,
                    'validate_headers' => true,
                ],
            ],
        ]);
        $event = new ImportValidateEvent(new ArrayCollection(), $resource, new \SplFileInfo($this->file), new NullLogger());

        (new ValidateCSVHeadersSubscriber())->onValidateSource($event);

        return $event->isValid();
    }
}
