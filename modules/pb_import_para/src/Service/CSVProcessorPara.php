<?php

declare(strict_types=1);

namespace Drupal\pb_import_para\Service;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\pb_import\Service\CsvFile;
use Drupal\pb_import\Service\FileManager;

/**
 * Service to process CSV files for importing paragraphs.
 */
class CSVProcessorPara {

  /**
   * Required CSV headers.
   */
  private const REQUIRED_HEADERS = [
    'csv_image_url',
    'csv_image_alt',
    'csv_image_title',
    'csv_target_title',
    'csv_target_tag',
    'csv_target_body',
  ];

  /**
   * Constructs a CSVProcessorPara object.
   *
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   * @param \Drupal\pb_import_para\Service\ParagraphCreator $paragraphCreator
   *   The paragraph creator service.
   * @param \Drupal\pb_import\Service\FileManager $fileManager
   *   The file manager service.
   */
  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly LoggerChannelInterface $logger,
    private readonly ParagraphCreator $paragraphCreator,
    private readonly FileManager $fileManager,
  ) {}

  /**
   * Processes the CSV file.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file entity.
   * @param string $parentTitle
   *   The title for the parent paragraph.
   * @param string $parentParagraphType
   *   The type of the parent paragraph.
   * @param string $parentEntityReferenceField
   *   The entity reference field of the parent paragraph.
   * @param string $sectionParagraphType
   *   The type of the section paragraph.
   * @param string $sectionEntityReferenceField
   *   The entity reference field of the section paragraph.
   * @param string $targetBundle
   *   The target bundle.
   * @param string $vocabularyName
   *   The vocabulary name.
   * @param string $imageFolderRelativePath
   *   The folder name for image files.
   * @param string $sectionTitleField
   *   The title field of the section paragraph.
   *
   * @return array{status: 'success'|'error', message: string, processed?: int, skipped?: int, skipped_rows?: list<int>, skip_reasons?: array<int, \Stringable>}
   *   The result of the CSV processing with keys:
   *   - status: 'success' or 'error'
   *   - message: Status message
   *   - processed: Number of rows processed
   *   - skipped: Number of rows skipped
   *   - skipped_rows: Array of skipped row numbers
   *   - skip_reasons: Why each row was skipped, keyed by row number
   */
  public function process(
    FileInterface $file,
    string $parentTitle,
    string $parentParagraphType,
    string $parentEntityReferenceField,
    string $sectionParagraphType,
    string $sectionEntityReferenceField,
    string $targetBundle,
    string $vocabularyName,
    string $imageFolderRelativePath,
    string $sectionTitleField,
  ): array {
    $real_path = $this->fileSystem->realpath($file->getFileUri());

    if ($real_path === FALSE) {
      return $this->errorResult('Failed to resolve file path.');
    }

    $this->logger->info('Processing CSV file at @path', ['@path' => $real_path]);

    $parse_result = $this->parseCsv($real_path);

    if ($parse_result['status'] === 'error') {
      return $parse_result;
    }

    return $this->processRows(
      $parse_result['rows'],
      $parse_result['skip_reasons'],
      $parentTitle,
      $parentParagraphType,
      $parentEntityReferenceField,
      $sectionParagraphType,
      $sectionEntityReferenceField,
      $targetBundle,
      $vocabularyName,
      $imageFolderRelativePath,
      $sectionTitleField
    );
  }

  /**
   * Parses CSV file and returns rows.
   *
   * @param string $filePath
   *   The file path.
   *
   * @return array{status: 'success', rows: array<int, array<string, string>>, skip_reasons: array<int, \Stringable>}|array{status: 'error', message: string, processed?: int, skipped?: int, skipped_rows?: list<int>, skip_reasons?: array<int, \Stringable>}
   *   Array with 'status', and either 'message' or 'rows' and 'skip_reasons',
   *   both keyed by row number. The header is row 1.
   */
  private function parseCsv(string $filePath): array {
    $handle = fopen($filePath, 'r');

    if ($handle === FALSE) {
      return $this->errorResult('Failed to open CSV file at ' . $filePath);
    }

    CsvFile::skipByteOrderMark($handle);

    // PHP 8.4 deprecates calling fgetcsv() without $escape, because the default
    // is changing. Passing '' (no escape character) rather than the historic
    // '\\' is deliberate: '' is RFC 4180, which is what a CSV export from
    // Excel, Sheets or a database actually produces, and it is the value PHP is
    // moving to. The old default also CORRUPTS ordinary data -- a field ending
    // in a backslash swallows the closing quote and merges the next column into
    // it, which for an import module means silently wrong content rather than
    // an error. None of this module's shipped CSVs contain a backslash, so the
    // sample data parses identically either way.
    $header = fgetcsv($handle, 0, ',', '"', '');

    if ($header === FALSE) {
      fclose($handle);
      return $this->errorResult('Failed to read CSV header.');
    }

    $header = array_map('trim', $header);

    $validation_result = $this->validateHeaders($header);
    if ($validation_result['status'] === 'error') {
      fclose($handle);
      return $validation_result;
    }

    $rows = [];
    $skip_reasons = [];
    $row_number = 1;

    while (($data = fgetcsv($handle, 0, ',', '"', '')) !== FALSE) {
      $row_number++;

      // A blank line holds no row, but it keeps its number.
      if ($data === [NULL]) {
        continue;
      }

      if (count($data) !== count($header)) {
        $this->logger->warning('Skipping malformed row @row_number', [
          '@row_number' => $row_number,
        ]);
        $skip_reasons[$row_number] = new PluralTranslatableMarkup(
          count($data),
          'it has 1 column instead of @expected.',
          'it has @count columns instead of @expected.',
          ['@expected' => count($header)],
        );
        continue;
      }

      // Only trim - do NOT use html_entity_decode (XSS risk).
      $data = array_map('trim', $data);
      $rows[$row_number] = array_combine($header, $data);
    }

    fclose($handle);

    return [
      'status' => 'success',
      'rows' => $rows,
      'skip_reasons' => $skip_reasons,
    ];
  }

  /**
   * Processes CSV rows and creates paragraphs.
   *
   * @param array<int, array<string, string>> $rows
   *   CSV rows, keyed by row number.
   * @param array<int, \Stringable> $skipReasons
   *   Why rows were already left out, keyed by row number.
   * @param string $parentTitle
   *   Parent title.
   * @param string $parentParagraphType
   *   Parent paragraph type.
   * @param string $parentEntityReferenceField
   *   Parent entity reference field.
   * @param string $sectionParagraphType
   *   Section paragraph type.
   * @param string $sectionEntityReferenceField
   *   Section entity reference field.
   * @param string $targetBundle
   *   Target bundle.
   * @param string $vocabularyName
   *   Vocabulary name.
   * @param string $imageFolderRelativePath
   *   Image folder path.
   * @param string $sectionTitleField
   *   Section title field.
   *
   * @return array{status: 'success'|'error', message: string, processed: int, skipped: int, skipped_rows: list<int>, skip_reasons: array<int, \Stringable>}
   *   Processing result.
   */
  private function processRows(
    array $rows,
    array $skipReasons,
    string $parentTitle,
    string $parentParagraphType,
    string $parentEntityReferenceField,
    string $sectionParagraphType,
    string $sectionEntityReferenceField,
    string $targetBundle,
    string $vocabularyName,
    string $imageFolderRelativePath,
    string $sectionTitleField,
  ): array {
    $processed = 0;
    $section_paragraphs = [];

    foreach ($rows as $row_number => $row) {
      $image_file = $row['csv_image_url'] ?? '';
      $body = $row['csv_target_body'] ?? '';

      if ($image_file === '' && $body === '') {
        $this->logger->warning('Skipping row @row_number: both image and body are empty.', [
          '@row_number' => $row_number,
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('both the image and the body are empty.');
        continue;
      }

      if ($image_file !== '' && !$this->fileManager->validateFileExtension($image_file)) {
        $this->logger->warning('Skipping row @row_number: @file is not an accepted image type', [
          '@row_number' => $row_number,
          '@file' => $image_file,
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('@file is not a jpg, jpeg, png, gif or webp image.', ['@file' => $image_file]);
        continue;
      }

      if ($image_file !== '' && !$this->isImageUrlValid($image_file, $imageFolderRelativePath)) {
        $this->logger->warning('Skipping row @row_number: invalid image URL @url', [
          '@row_number' => $row_number,
          '@url' => $image_file,
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('the image @file was not found in the image folder.', ['@file' => $image_file]);
        continue;
      }

      $section_paragraph = $this->createSectionParagraph(
        $row,
        $parentTitle,
        $sectionParagraphType,
        $sectionEntityReferenceField,
        $targetBundle,
        $vocabularyName,
        $imageFolderRelativePath,
        $sectionTitleField
      );

      if ($section_paragraph instanceof ParagraphInterface) {
        $section_paragraphs[] = [
          'target_id' => $section_paragraph->id(),
          'target_revision_id' => $section_paragraph->getRevisionId(),
        ];
        $processed++;
      }
      else {
        $this->logger->error('Failed to create section paragraph for row @row_number', [
          '@row_number' => $row_number,
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('its paragraph could not be created. See the site log.');
      }
    }

    ksort($skipReasons);

    if (empty($section_paragraphs)) {
      return $this->errorResult(
        'No section paragraphs were created. Ensure at least one row has valid image or body content.',
        $processed,
        $skipReasons
      );
    }

    $parent_paragraph = $this->createParentParagraph(
      $parentTitle,
      $parentParagraphType,
      $parentEntityReferenceField,
      $section_paragraphs,
      $imageFolderRelativePath,
      $vocabularyName
    );

    if (!$parent_paragraph instanceof ParagraphInterface) {
      return $this->errorResult(
        'Failed to create parent paragraph.',
        $processed,
        $skipReasons
      );
    }

    $this->logger->info('Created parent paragraph "@title" with @count sections.', [
      '@title' => $parentTitle,
      '@count' => count($section_paragraphs),
    ]);

    return [
      'status' => 'success',
      'message' => 'CSV processed successfully',
      'processed' => $processed,
      'skipped' => count($skipReasons),
      'skipped_rows' => array_keys($skipReasons),
      'skip_reasons' => $skipReasons,
    ];
  }

  /**
   * Creates a section paragraph.
   *
   * @param array<string, string> $row
   *   CSV row data.
   * @param string $parentTitle
   *   Parent title.
   * @param string $sectionParagraphType
   *   Section type.
   * @param string $sectionEntityReferenceField
   *   Section reference field.
   * @param string $targetBundle
   *   Target bundle.
   * @param string $vocabularyName
   *   Vocabulary name.
   * @param string $imageFolderRelativePath
   *   Image folder path.
   * @param string $sectionTitleField
   *   Section title field.
   *
   * @return \Drupal\paragraphs\ParagraphInterface|null
   *   Created paragraph or NULL.
   */
  private function createSectionParagraph(
    array $row,
    string $parentTitle,
    string $sectionParagraphType,
    string $sectionEntityReferenceField,
    string $targetBundle,
    string $vocabularyName,
    string $imageFolderRelativePath,
    string $sectionTitleField,
  ): ?ParagraphInterface {
    $image_file = $row['csv_image_url'] ?? '';
    $image_alt = $image_file === '' ? '' : ($row['csv_image_alt'] ?? '');
    $image_title = $image_file === '' ? '' : ($row['csv_image_title'] ?? '');

    $child_data = [
      'pb_target_image' => $image_file,
      'csv_image_alt' => $image_alt,
      'csv_image_title' => $image_title,
      'pb_target_tag' => $row['csv_target_tag'] ?? '',
      'pb_target_body' => $row['csv_target_body'] ?? '',
    ];

    $child_paragraph = $this->paragraphCreator->createParagraph(
      $child_data,
      $imageFolderRelativePath,
      $targetBundle,
      $vocabularyName
    );

    if (!$child_paragraph instanceof ParagraphInterface) {
      return NULL;
    }

    $section_data = [
      'pb_content_title' => $parentTitle,
      $sectionTitleField => $row['csv_target_title'] ?? '',
      $sectionEntityReferenceField => [
        [
          'target_id' => $child_paragraph->id(),
          'target_revision_id' => $child_paragraph->getRevisionId(),
        ],
      ],
    ];

    return $this->paragraphCreator->createParagraph(
      $section_data,
      $imageFolderRelativePath,
      $sectionParagraphType,
      $vocabularyName
    );
  }

  /**
   * Creates parent paragraph.
   *
   * @param string $parentTitle
   *   Parent title.
   * @param string $parentParagraphType
   *   Parent type.
   * @param string $parentEntityReferenceField
   *   Parent reference field.
   * @param list<array{target_id: int|string|null, target_revision_id: int|string|null}> $sectionParagraphs
   *   Section paragraphs.
   * @param string $imageFolderRelativePath
   *   Image folder path.
   * @param string $vocabularyName
   *   Vocabulary name.
   *
   * @return \Drupal\paragraphs\ParagraphInterface|null
   *   Created paragraph or NULL.
   */
  private function createParentParagraph(
    string $parentTitle,
    string $parentParagraphType,
    string $parentEntityReferenceField,
    array $sectionParagraphs,
    string $imageFolderRelativePath,
    string $vocabularyName,
  ): ?ParagraphInterface {
    $parent_data = [
      'pb_content_title' => $parentTitle,
      $parentEntityReferenceField => $sectionParagraphs,
    ];

    return $this->paragraphCreator->createParagraph(
      $parent_data,
      $imageFolderRelativePath,
      $parentParagraphType,
      $vocabularyName,
      TRUE
    );
  }

  /**
   * Validates image URL.
   *
   * @param string $url
   *   Image filename.
   * @param string $folder
   *   Folder path.
   *
   * @return bool
   *   TRUE if valid.
   */
  private function isImageUrlValid(string $url, string $folder): bool {
    if (!$this->fileManager->isInsideFolder($url)) {
      return FALSE;
    }

    $folder = rtrim($folder, '/') . '/';
    $file_uri = 'public://' . $folder . $url;
    $file_path = $this->fileSystem->realpath($file_uri);

    if ($file_path === FALSE || !file_exists($file_path)) {
      $this->logger->warning('File does not exist: @file_uri', [
        '@file_uri' => $file_uri,
      ]);
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Validates CSV headers.
   *
   * @param list<string> $header
   *   CSV headers.
   *
   * @return array{status: 'success'}|array{status: 'error', message: string}
   *   Validation result.
   */
  private function validateHeaders(array $header): array {
    $missing_headers = array_diff(self::REQUIRED_HEADERS, $header);
    $extra_headers = array_diff($header, self::REQUIRED_HEADERS);

    if (empty($missing_headers) && empty($extra_headers)) {
      return ['status' => 'success'];
    }

    $error_message = 'CSV header validation failed. ';
    if (!empty($missing_headers)) {
      $error_message .= 'Missing headers: ' . implode(', ', $missing_headers) . '. ';
    }
    if (!empty($extra_headers)) {
      $error_message .= 'Extra headers: ' . implode(', ', $extra_headers) . '.';
    }

    $this->logger->error('@message', ['@message' => $error_message]);
    return ['status' => 'error', 'message' => $error_message];
  }

  /**
   * Creates error result array.
   *
   * @param string $message
   *   Error message.
   * @param int $processed
   *   Processed count.
   * @param array<int, \Stringable> $skipReasons
   *   Why each row was skipped, keyed by row number.
   *
   * @return array{status: 'error', message: string, processed: int, skipped: int, skipped_rows: list<int>, skip_reasons: array<int, \Stringable>}
   *   Error result.
   */
  private function errorResult(
    string $message,
    int $processed = 0,
    array $skipReasons = [],
  ): array {
    return [
      'status' => 'error',
      'message' => $message,
      'processed' => $processed,
      'skipped' => count($skipReasons),
      'skipped_rows' => array_keys($skipReasons),
      'skip_reasons' => $skipReasons,
    ];
  }

}
