<?php

declare(strict_types=1);

namespace Drupal\pb_import\Service;

/**
 * What the import processors share about reading a CSV file.
 */
final class CsvFile {

  /**
   * The mark a spreadsheet program puts before the text of a "CSV UTF-8" file.
   */
  private const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

  /**
   * Moves a newly opened file past its byte-order mark, if it has one.
   *
   * Call it before the first fgetcsv(): with the mark in front, a quoted first
   * header keeps its quotes and cannot be cleaned up afterwards.
   *
   * @param resource $handle
   *   The file, open for reading at its start.
   */
  public static function skipByteOrderMark($handle): void {
    if (fread($handle, strlen(self::BYTE_ORDER_MARK)) !== self::BYTE_ORDER_MARK) {
      rewind($handle);
    }
  }

}
