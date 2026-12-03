<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\HttpException;
use Burrow\Core\Session;
use Burrow\Repositories\BookRepository;
use Burrow\Repositories\ImportRepository;
use Burrow\Services\GoodreadsCsvParser;
use Burrow\Services\GoodreadsImporter;
use RuntimeException;

/**
 * Bringing a library across from Goodreads, in four steps:
 *   1. upload the CSV export (rows are saved straight away)
 *   2. the status page matches rows in small batches via fetch()
 *   3. the review page shows anything we couldn't match confidently
 *   4. finish copies everything onto the reader's shelves
 */
final class ImportController extends Controller
{
    // Small batches keep each request quick, even when Open Library is slow
    private const BATCH_SIZE = 15;

    private const MAX_UPLOAD_BYTES = 15 * 1024 * 1024;

    public function start(): void
    {
        $user = $this->requireUser();

        $this->render('imports/start.twig', [
            'recent_imports' => (new ImportRepository($this->app->db()))->latestFor($user['id']),
        ]);
    }

    public function upload(): void
    {
        $user = $this->requireUser();
        $file = $_FILES['export'] ?? null;

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Session::flash('error', 'Please choose your goodreads_library_export.csv file.');
            $this->redirect('/import');
        }

        if ($file['size'] > self::MAX_UPLOAD_BYTES) {
            Session::flash('error', 'That file is too big. Goodreads exports are usually well under 15 MB.');
            $this->redirect('/import');
        }

        $imports = new ImportRepository($this->app->db());
        $originalName = mb_substr(basename((string) $file['name']), 0, 255);

        try {
            $importId = $this->app->db()->transaction(function () use ($imports, $user, $originalName, $file): int {
                $importId = $imports->create($user['id'], $originalName);
                $rowCount = 0;

                foreach ((new GoodreadsCsvParser())->parse($file['tmp_name']) as $csvLine => $row) {
                    $imports->addRow($importId, $csvLine, $row);
                    $rowCount++;
                }

                if ($rowCount === 0) {
                    throw new RuntimeException('We couldn\'t find any books in that file.');
                }

                $imports->saveTotals($importId);

                return $importId;
            });
        } catch (RuntimeException $error) {
            Session::flash('error', $error->getMessage());
            $this->redirect('/import');
        }

        $this->redirect('/import/' . $importId);
    }

    public function status(string $id): void
    {
        $user = $this->requireUser();
        $import = $this->findImport($user['id'], $id);

        if ($import['status'] === 'needs_review') {
            $this->redirect('/import/' . $import['id'] . '/review');
        }

        $this->render('imports/status.twig', [
            'import' => $import,
            'counts' => (new ImportRepository($this->app->db()))->counts($import['id']),
        ]);
    }

    /**
     * Match one batch. Called repeatedly by the status page until done.
     */
    public function process(string $id): void
    {
        $user = $this->requireUser();
        $import = $this->findImport($user['id'], $id);
        $imports = new ImportRepository($this->app->db());

        if (in_array($import['status'], ['queued', 'processing'], true)) {
            $imports->setStatus($import['id'], 'processing');
            $this->importer()->processBatch($import['id'], self::BATCH_SIZE);
        }

        $counts = $imports->counts($import['id']);
        $isDone = $counts['processed'] >= $counts['total'];

        if ($isDone && in_array($import['status'], ['queued', 'processing'], true)) {
            $imports->setStatus($import['id'], 'needs_review');
        }

        $this->json([
            'ok' => true,
            'done' => $isDone,
            'processed' => $counts['processed'],
            'total' => $counts['total'],
            'next_url' => '/import/' . $import['id'] . '/review',
        ]);
    }

    public function review(string $id): void
    {
        $user = $this->requireUser();
        $import = $this->findImport($user['id'], $id);
        $imports = new ImportRepository($this->app->db());

        if (in_array($import['status'], ['queued', 'processing'], true)) {
            $this->redirect('/import/' . $import['id']);
        }

        $this->render('imports/review.twig', [
            'import' => $import,
            'counts' => $imports->counts($import['id']),
            'rows' => $imports->rowsNeedingReview($import['id']),
        ]);
    }

    /**
     * The reader picked a book for a row, or chose to skip it.
     */
    public function resolveRow(string $id, string $row): void
    {
        $user = $this->requireUser();
        $import = $this->findImport($user['id'], $id);
        $imports = new ImportRepository($this->app->db());
        $importRow = $imports->findRow($import['id'], $this->idFrom($row));

        if ($importRow === null) {
            $this->json(['ok' => false, 'error' => 'We couldn\'t find that row.'], 404);
        }

        if ($this->input('skip') === '1') {
            $imports->saveMatch($importRow['id'], 'skipped', null, null, null);
            $this->json(['ok' => true, 'label' => 'Skipped']);
        }

        $workId = $this->input('work_id');
        $work = ctype_digit($workId) ? (new BookRepository($this->app->db()))->findWork((int) $workId) : null;

        if ($work === null) {
            $this->json(['ok' => false, 'error' => 'That book doesn\'t exist.'], 422);
        }

        $imports->saveMatch($importRow['id'], 'confirmed', $work['id'], null, 1.0);
        $this->json(['ok' => true, 'label' => 'Matched to ' . $work['title']]);
    }

    public function finish(string $id): void
    {
        $user = $this->requireUser();
        $import = $this->findImport($user['id'], $id);

        if ($import['status'] !== 'needs_review') {
            $this->redirect('/import/' . $import['id']);
        }

        $appliedCount = $this->importer()->apply($user['id'], $import['id']);

        Session::flash('success', 'Done! ' . $appliedCount . ' book' . ($appliedCount === 1 ? '' : 's') . ' moved into your burrow.');
        $this->redirect('/my-books');
    }

    private function findImport(int $userId, string $id): array
    {
        $import = (new ImportRepository($this->app->db()))->find($userId, $this->idFrom($id));

        if ($import === null) {
            throw new HttpException(404, 'We couldn\'t find that import.');
        }

        return $import;
    }

    private function importer(): GoodreadsImporter
    {
        return new GoodreadsImporter($this->app->db(), $this->app->openLibrary());
    }
}
