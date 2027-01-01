<?php

declare(strict_types=1);

namespace Drupal\Tests\pb_import_para\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\file\FileInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\pb_import\Service\FileManager;
use Drupal\pb_import_para\Service\CSVProcessorPara;
use Drupal\pb_import_para\Service\ParagraphCreator;
use Drupal\Tests\UnitTestCase;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * How the paragraph importer reads a CSV file.
 */
#[Group('pb_import')]
class CSVProcessorParaCsvTest extends UnitTestCase {

  /**
   * The header row.
   */
  private const string HEADER = 'csv_image_url,csv_image_alt,csv_image_title,csv_target_title,csv_target_tag,csv_target_body';

  /**
   * A complete row without an image.
   */
  private const string GOOD_ROW = ',,,Section one,Alpha,Body one';

  /**
   * A complete row that names an image file that does not exist.
   */
  private const string BAD_IMAGE_ROW = 'missing.png,Alt,Title,Section two,Alpha,Body two';

  /**
   * The ways a UTF-8 file can start.
   *
   * @return array<string, array{string, bool}>
   *   The bytes before the header, and whether the header cells are quoted.
   */
  public static function fileStartProvider(): array {
    return [
      'without a byte-order mark' => ['', FALSE],
      'without a byte-order mark, quoted header' => ['', TRUE],
      'with a byte-order mark' => ["\xEF\xBB\xBF", FALSE],
      'with a byte-order mark, quoted header' => ["\xEF\xBB\xBF", TRUE],
    ];
  }

  /**
   * A file saved as "CSV UTF-8" is accepted like any other.
   */
  #[DataProvider('fileStartProvider')]
  public function testFileStart(string $start, bool $quoted): void {
    $header = $quoted ? '"' . str_replace(',', '","', self::HEADER) . '"' : self::HEADER;
    $result = $this->import($start . $header . "\n" . self::GOOD_ROW . "\n");

    $this->assertSame('success', $result['status'], $result['message']);
    $this->assertSame(1, $result['processed']);
  }

  /**
   * Files with rows that cannot be imported.
   *
   * @return array<string, array{list<string>, list<int>}>
   *   The rows under the header, and the numbers of the rows to report. The
   *   header is row 1.
   */
  public static function skippedRowProvider(): array {
    return [
      'a bad image' => [[self::GOOD_ROW, self::BAD_IMAGE_ROW], [3]],
      'a malformed row before a bad image' => [['only,three,columns', self::BAD_IMAGE_ROW], [2, 3]],
      'a bad image before a malformed row' => [[self::BAD_IMAGE_ROW, 'only,three,columns'], [2, 3]],
      'a file that is not an image' => [['notes.pdf,Alt,Title,Section two,Alpha,Body two', self::GOOD_ROW], [2]],
      'an image outside the image folder' => [
        [
          '../other/photo.png,Alt,Title,Section two,Alpha,Body two',
          '2024/../../photo.png,Alt,Title,Section two,Alpha,Body two',
          self::GOOD_ROW,
        ],
        [2, 3],
      ],
      'an image name with a backslash' => [
        [
          '..\\other\\photo.png,Alt,Title,Section two,Alpha,Body two',
          self::GOOD_ROW,
        ],
        [2],
      ],
      'an image name with a NUL character' => [
        [
          "photo\0.png" . ',Alt,Title,Section two,Alpha,Body two',
          self::GOOD_ROW,
        ],
        [2],
      ],
      'a blank line is no row but keeps its number' => [[self::GOOD_ROW, '', self::BAD_IMAGE_ROW, ''], [4]],
    ];
  }

  /**
   * Every row left out is counted and reported by its own number.
   *
   * @param list<string> $rows
   *   The rows under the header.
   * @param list<int> $expected
   *   The row numbers to report.
   */
  #[DataProvider('skippedRowProvider')]
  public function testSkippedRowsAreReported(array $rows, array $expected): void {
    $result = $this->import(implode("\n", [self::HEADER, ...$rows]) . "\n");

    $this->assertSame(
      ['skipped' => count($expected), 'skipped_rows' => $expected],
      ['skipped' => $result['skipped'], 'skipped_rows' => $result['skipped_rows']],
    );
    $this->assertSame($expected, array_keys($result['skip_reasons']), 'Every skipped row has a reason.');
  }

  /**
   * The reason for a malformed row reads well for one column and for more.
   */
  public function testColumnCountReason(): void {
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    $result = $this->import(self::HEADER . "\none\none,two\n");
    $this->assertSame([
      2 => 'it has 1 column instead of 6.',
      3 => 'it has 2 columns instead of 6.',
    ], array_map('strval', $result['skip_reasons']));
  }

  /**
   * An image in a subfolder of the image folder is imported.
   */
  public function testImageInSubfolder(): void {
    $result = $this->import(self::HEADER . "\n2024/photo.png,Alt,Title,Section two,Alpha,Body two\n");
    $this->assertSame(1, $result['processed']);
  }

  /**
   * The text of a header cell is a value in the log entry, not its message.
   */
  public function testHeaderErrorLogEntry(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())
      ->method('error')
      ->with('@message', $this->callback(
        static fn (array $context): bool => str_contains($context['@message'], 'Extra headers: <b>other</b>'),
      ));

    $result = $this->import(self::HEADER . ",<b>other</b>\n", $logger);
    $this->assertSame('error', $result['status']);
  }

  /**
   * Runs the importer on a CSV text.
   *
   * @param string $csv
   *   The file content.
   * @param \Drupal\Core\Logger\LoggerChannelInterface|null $logger
   *   (optional) The logger to use.
   *
   * @return array<string, mixed>
   *   The result of the import.
   */
  private function import(string $csv, ?LoggerChannelInterface $logger = NULL): array {
    $root = vfsStream::setup('files', NULL, ['import.csv' => $csv]);
    $path = $root->url() . '/import.csv';

    // The CSV file and every "photo.png" exist; other names resolve to nothing.
    $fileSystem = $this->createStub(FileSystemInterface::class);
    $fileSystem->method('realpath')->willReturnCallback(
      // As PHP's own realpath(), which refuses a NUL character.
      static fn (string $uri): string|false => match (TRUE) {
        str_contains($uri, "\0") => throw new \ValueError('The path must not contain any null bytes'),
        $uri === 'public://import.csv', str_ends_with($uri, 'photo.png') => $path,
        default => FALSE,
      },
    );
    $file = $this->createStub(FileInterface::class);
    $file->method('getFileUri')->willReturn('public://import.csv');

    $paragraph = $this->createStub(ParagraphInterface::class);
    $paragraph->method('id')->willReturn(1);
    $paragraph->method('getRevisionId')->willReturn(1);
    $creator = $this->createStub(ParagraphCreator::class);
    $creator->method('createParagraph')->willReturn($paragraph);

    $logger ??= $this->createStub(LoggerChannelInterface::class);
    $processor = new CSVProcessorPara(
      $fileSystem,
      $logger,
      $creator,
      new FileManager($fileSystem, $this->createStub(EntityTypeManagerInterface::class), $logger),
    );
    return $processor->process(
      $file,
      'Imported',
      'slideshow_bundle',
      'pb_content_slideshow_section',
      'slideshow_section_bundle',
      'pb_content_slideshow_body',
      'pb_target_bundle',
      'pb_slideshow_tag',
      'images',
      'pb_content_slideshow_title',
    );
  }

}
