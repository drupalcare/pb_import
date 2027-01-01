<?php

declare(strict_types=1);

namespace Drupal\pb_import\Form;

/**
 * Lists the CSV rows an import left out, for the import forms.
 */
trait SkippedRowsTrait {

  /**
   * Shows the skipped rows with their reasons, up to a limit.
   *
   * @param array<int, string|\Stringable> $reasons
   *   The reason for each skipped row, keyed by row number.
   */
  protected function showSkippedRows(array $reasons): void {
    if ($reasons === []) {
      return;
    }

    // A large file can have thousands; the log holds every one of them.
    $limit = 20;
    $this->messenger()->addWarning($this->formatPlural(
      count($reasons),
      '1 row was skipped. The header is row 1.',
      '@count rows were skipped. The header is row 1.',
    ));
    foreach (array_slice($reasons, 0, $limit, TRUE) as $row_number => $reason) {
      $this->messenger()->addWarning($this->t('Row @row: @reason', [
        '@row' => $row_number,
        '@reason' => $reason,
      ]));
    }
    if (count($reasons) > $limit) {
      $this->messenger()->addWarning($this->formatPlural(
        count($reasons) - $limit,
        '1 more row was skipped. The site log lists every skipped row.',
        '@count more rows were skipped. The site log lists every skipped row.',
      ));
    }
  }

}
