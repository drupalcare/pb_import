<?php

declare(strict_types=1);

namespace Drupal\pb_import_node\Service;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\pb_import\Service\CsvFile;
use Drupal\pb_import\Service\FileManager;

/**
 * Service to process CSV files for importing nodes.
 */
class CSVProcessorNode {

  /**
   * Required CSV headers.
   */
  private const REQUIRED_HEADERS = [
    'csv_image_url',
    'csv_node_title',
    'csv_image_alt',
    'csv_image_title',
    'csv_node_tag',
    'csv_node_body',
  ];

  /**
   * Constructs a CSVProcessorNode object.
   *
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   * @param \Drupal\pb_import_node\Service\NodeCreator $creator
   *   The node creator service.
   * @param \Drupal\pb_import\Service\FileManager $fileManager
   *   The file manager service.
   */
  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly LoggerChannelInterface $logger,
    private readonly NodeCreator $creator,
    private readonly FileManager $fileManager,
  ) {}

  /**
   * Processes the CSV file.
   *
   * @param \Drupal\file\FileInterface $csvFile
   *   The CSV file entity.
   * @param string $folderName
   *   The folder name for image files.
   * @param string $contentType
   *   The content type.
   * @param string $vocabularyName
   *   The vocabulary name.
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
    FileInterface $csvFile,
    string $folderName,
    string $contentType,
    string $vocabularyName,
  ): array {
    $real_path = $this->fileSystem->realpath($csvFile->getFileUri());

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
      $folderName,
      $contentType,
      $vocabularyName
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
   * Processes CSV rows and creates nodes.
   *
   * @param array<int, array<string, string>> $rows
   *   CSV rows, keyed by row number.
   * @param array<int, \Stringable> $skipReasons
   *   Why rows were already left out, keyed by row number.
   * @param string $folderName
   *   Folder name.
   * @param string $contentType
   *   Content type.
   * @param string $vocabularyName
   *   Vocabulary name.
   *
   * @return array{status: 'success'|'error', message: string, processed: int, skipped: int, skipped_rows: list<int>, skip_reasons: array<int, \Stringable>}
   *   Processing result.
   */
  private function processRows(
    array $rows,
    array $skipReasons,
    string $folderName,
    string $contentType,
    string $vocabularyName,
  ): array {
    $processed = 0;

    foreach ($rows as $row_number => $row) {
      $image_url = $row['csv_image_url'] ?? '';
      $node_title = $row['csv_node_title'] ?? '';
      $node_body = $row['csv_node_body'] ?? '';

      // Node must have a title and either image or body.
      if ($node_title === '' || ($image_url === '' && $node_body === '')) {
        $this->logger->warning('Skipping row @row_number: missing title or both image and body', [
          '@row_number' => $row_number,
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('the title is missing, or both the image and the body are empty.');
        continue;
      }

      // Validate image if provided.
      if ($image_url !== '' && !$this->fileManager->validateFileExtension($image_url)) {
        $this->logger->warning('Skipping row @row_number: @file is not an accepted image type', [
          '@row_number' => $row_number,
          '@file' => $image_url,
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('@file is not a jpg, jpeg, png, gif or webp image.', ['@file' => $image_url]);
        continue;
      }

      if ($image_url !== '' && !$this->isImageUrlValid($image_url, $folderName)) {
        $this->logger->warning('Skipping row @row_number: invalid image URL @url', [
          '@row_number' => $row_number,
          '@url' => $image_url,
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('the image @file was not found in the image folder.', ['@file' => $image_url]);
        continue;
      }

      // If image is empty, clear alt and title.
      if ($image_url === '') {
        $row['csv_image_alt'] = '';
        $row['csv_image_title'] = '';
      }

      try {
        $result = $this->creator->create($row, $folderName, $contentType, $vocabularyName);
        if ($result) {
          $processed++;
        }
        else {
          $this->logger->warning('Failed to create node for row @row_number', [
            '@row_number' => $row_number,
          ]);
          $skipReasons[$row_number] = new TranslatableMarkup('its page could not be created. See the site log.');
        }
      }
      catch (\Exception $e) {
        $this->logger->error('Error processing row @row_number: @error', [
          '@row_number' => $row_number,
          '@error' => $e->getMessage(),
        ]);
        $skipReasons[$row_number] = new TranslatableMarkup('its page could not be created. See the site log.');
      }
    }

    ksort($skipReasons);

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
