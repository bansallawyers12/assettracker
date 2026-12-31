<?php

namespace App\Services;

use App\Support\BankStatementXlsxReader;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;

class BankCsvStatementParser
{
    /** @var list<string> */
    private const DATE_COLUMNS = [
        'date', 'transaction date', 'trans date', 'value date', 'posting date', 'post date',
        'txn date', 'tran date', 'processed date', 'effective date', 'posted date',
        'accounting date', 'settlement date', 'booking date', 'activity date',
    ];

    /** @var list<string> */
    private const DESCRIPTION_COLUMNS = [
        'description', 'details', 'particulars', 'narration', 'memo', 'payee', 'payer',
        'original description', 'narrative', 'transaction description', 'transaction details',
        'merchant', 'transaction narrative', 'payment details', 'tran description',
        'merchant name', 'transaction particulars', 'commentary', 'notes', 'reference details',
    ];

    /** @var list<string> */
    private const DEBIT_COLUMNS = [
        'debit', 'debit amount', 'withdrawal', 'withdrawals', 'out', 'dr', 'expense',
        'money out', 'spent', 'debited',
    ];

    /** @var list<string> */
    private const CREDIT_COLUMNS = [
        'credit', 'credit amount', 'deposit', 'deposits', 'in', 'cr', 'income',
        'money in', 'received', 'receipts', 'credited',
    ];

    /** @var list<string> */
    private const AMOUNT_COLUMNS = [
        'amount', 'transaction amount', 'net amount', 'value', 'txn amount',
        'aud amount', 'amount (aud)', 'amount aud', 'transaction value', 'aud$',
    ];

    /** @var list<string> */
    private const REFERENCE_COLUMNS = [
        'reference', 'ref', 'transaction id', 'cheque no', 'cheque number',
        'receipt number', 'serial', 'trace id', 'bank reference',
    ];

    /** @var list<string> */
    private const PAYEE_COLUMNS = [
        'payee', 'payer', 'payee name', 'payer name',
    ];

    /** @var list<string> */
    private const BALANCE_COLUMNS = [
        'balance', 'running balance', 'account balance', 'available balance', 'closing balance',
    ];

    /** @var list<string> */
    private const CATEGORY_COLUMNS = ['category'];

    /** @var list<string> */
    private const SUBCATEGORY_COLUMNS = ['subcategory', 'sub category', 'sub-category'];

    /** @var list<string> */
    private const ORIGINAL_DESCRIPTION_COLUMNS = ['original description'];

    /**
     * Australian day/month slash formats come before US m/d so ambiguous values
     * like 01/09/2025 mean 1 Sep, not 9 Jan. Unpadded j/n variants cover bank CSVs.
     *
     * @var list<string>
     */
    private const DATE_FORMATS = [
        'Y-m-d',
        'd/m/Y', 'j/n/Y', 'j/m/Y', 'd/n/Y',
        'd-m-Y', 'j-n-Y', 'j-m-Y', 'd-n-Y',
        'd/m/y', 'j/n/y', 'j/m/y', 'd/n/y',
        'd-m-y', 'j-n-y',
        'm/d/Y', 'n/j/Y', 'm-d-Y',
        'Y/m/d',
        'd M Y', 'j M Y', 'M d, Y', 'd-M-y', 'j-M-y', 'd-M-Y', 'j-M-Y', 'd M y', 'j M y',
    ];

    /** @var list<string> */
    private const SUPPORTED_EXTENSIONS = ['csv', 'txt', 'xlsx'];

    /** @var list<string> */
    public const MAPPING_FIELDS = ['date', 'description', 'amount', 'debit', 'credit', 'payee', 'reference', 'balance'];

    public function __construct(
        private BankStatementXlsxReader $xlsxReader = new BankStatementXlsxReader
    ) {}

    /**
     * Inspect a CSV and return headers, sample rows, and an auto-suggested column mapping.
     *
     * @return array{success: bool, headers?: list<string>, sample_rows?: list<array<string, string>>, suggested_mapping?: array<string, string|null>, profile?: string, row_count?: int, error?: string}
     */
    public function inspectFile(string $filePath): array
    {
        if (! is_file($filePath)) {
            return ['success' => false, 'error' => "File not found: {$filePath}"];
        }

        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (! in_array($extension, self::SUPPORTED_EXTENSIONS, true)) {
            return [
                'success' => false,
                'error' => 'Only CSV or Excel (.xlsx) bank statements are supported. Export .xls workbooks as .xlsx or CSV first.',
            ];
        }

        try {
            $rows = $this->readTabularFile($filePath);
            if ($rows === []) {
                return [
                    'success' => false,
                    'error' => 'File is empty or has no data rows.',
                ];
            }

            $headers = array_keys($rows[0]);
            $profile = $this->detectProfile($headers);
            $suggested = $this->suggestMapping($headers, $rows);

            return [
                'success' => true,
                'headers' => $headers,
                'sample_rows' => array_slice($rows, 0, 8),
                'suggested_mapping' => $suggested,
                'mapping_complete' => $this->validateMapping($suggested, $headers) === null,
                'profile' => $profile,
                'row_count' => count($rows),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Parse a stored CSV bank statement file.
     *
     * @param  array<string, string|null>|null  $columnMapping
     * @return array{success: bool, entries?: list<array<string, mixed>>, error?: string, message?: string, profile?: string}
     */
    public function parseFile(string $filePath, string $bankName = '', ?array $columnMapping = null): array
    {
        if (! is_file($filePath)) {
            return [
                'success' => false,
                'error' => "File not found: {$filePath}",
            ];
        }

        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (! in_array($extension, self::SUPPORTED_EXTENSIONS, true)) {
            return [
                'success' => false,
                'error' => 'Only CSV or Excel (.xlsx) bank statements are supported. Export .xls workbooks as .xlsx or CSV first.',
            ];
        }

        try {
            $rows = $this->readTabularFile($filePath);

            if ($rows === []) {
                return [
                    'success' => true,
                    'entries' => [],
                    'message' => 'File is empty',
                    'profile' => 'generic',
                ];
            }

            $headers = array_keys($rows[0]);
            $profile = $this->detectProfile($headers);
            $mapping = $columnMapping ?? $this->suggestMapping($headers, $rows);

            $mappingError = $this->validateMapping($mapping, $headers);
            if ($mappingError !== null) {
                return [
                    'success' => false,
                    'error' => $mappingError,
                ];
            }

            $entries = $this->extractEntries($rows, $headers, $profile, $bankName, $mapping);

            return [
                'success' => true,
                'entries' => $entries,
                'profile' => $profile,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Auto-detect mapping from header names and sample cell content.
     * Works even when columns are out of order or poorly named.
     *
     * @param  list<string>  $headers
     * @param  list<array<string, string|null>>  $rows
     * @return array<string, string|null>
     */
    public function suggestMapping(array $headers, array $rows): array
    {
        $byName = [
            'date' => $this->findColumn($headers, self::DATE_COLUMNS),
            'description' => $this->findColumn($headers, self::DESCRIPTION_COLUMNS),
            'amount' => $this->findColumn($headers, self::AMOUNT_COLUMNS),
            'debit' => $this->findColumn($headers, self::DEBIT_COLUMNS),
            'credit' => $this->findColumn($headers, self::CREDIT_COLUMNS),
            'reference' => $this->findColumn($headers, self::REFERENCE_COLUMNS),
            'payee' => $this->findColumn($headers, self::PAYEE_COLUMNS),
            'balance' => $this->findColumn($headers, self::BALANCE_COLUMNS),
        ];

        if ($byName['description'] !== null && $byName['payee'] === $byName['description']) {
            $byName['payee'] = null;
        }

        $sample = array_slice($rows, 0, 25);
        $scores = [];
        foreach ($headers as $header) {
            $scores[$header] = $this->scoreColumnContent($sample, $header);
        }

        if ($byName['date'] === null) {
            $byName['date'] = $this->bestUnusedHeader($scores, $byName, 'date');
        }

        if ($byName['amount'] === null && $byName['debit'] === null && $byName['credit'] === null) {
            $byName['amount'] = $this->bestUnusedHeader($scores, $byName, 'amount');
        }

        if ($byName['description'] === null) {
            $byName['description'] = $this->bestUnusedHeader($scores, $byName, 'description');
        }

        if ($byName['balance'] === null) {
            $candidate = $this->bestUnusedHeader($scores, $byName, 'balance');
            if ($candidate !== null && ($scores[$candidate]['balance'] ?? 0) >= 0.4) {
                $byName['balance'] = $candidate;
            }
        }

        // A single signed Amount column must not also be treated as debit+credit (nets to zero).
        if ($byName['amount'] !== null) {
            if ($byName['debit'] === $byName['amount']) {
                $byName['debit'] = null;
            }
            if ($byName['credit'] === $byName['amount']) {
                $byName['credit'] = null;
            }
        }

        return $byName;
    }

    /**
     * @param  array<string, string|null>  $mapping
     * @param  list<string>  $headers
     */
    public function validateMapping(array $mapping, array $headers): ?string
    {
        $headerSet = array_fill_keys($headers, true);

        foreach (['date', 'description', 'amount', 'debit', 'credit', 'payee', 'reference', 'balance'] as $field) {
            $column = $mapping[$field] ?? null;
            if ($column === null || $column === '') {
                continue;
            }
            if (! isset($headerSet[$column])) {
                return "Mapped column [{$column}] for {$field} was not found in the file headers.";
            }
        }

        if (empty($mapping['date'])) {
            return 'Date (or Transaction Date) is required. Drag or select the date column.';
        }

        if (empty($mapping['description'])) {
            return 'Description is required. Drag or select the description column.';
        }

        $hasAmount = ! empty($mapping['amount']);
        $hasDebit = ! empty($mapping['debit']);
        $hasCredit = ! empty($mapping['credit']);

        if (! $hasAmount && ! $hasDebit && ! $hasCredit) {
            return 'Amount is required. Map Amount, or Debit and/or Credit columns.';
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readTabularFile(string $filePath): array
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($extension === 'xlsx') {
            return $this->associateHeaderRows($this->xlsxReader->readRows($filePath));
        }

        return $this->readCsv($filePath);
    }

    /**
     * @param  list<list<string>>  $matrix
     * @return list<array<string, string|null>>
     */
    private function associateHeaderRows(array $matrix): array
    {
        if ($matrix === []) {
            return [];
        }

        $headers = $this->ensureUniqueHeaders(array_map(
            static fn ($column) => trim((string) $column),
            $matrix[0]
        ));
        $headerCount = count($headers);
        $rows = [];

        foreach (array_slice($matrix, 1) as $row) {
            if ($this->matrixRowIsEmpty($row)) {
                continue;
            }

            if (count($row) < $headerCount) {
                $row = array_pad($row, $headerCount, '');
            } elseif (count($row) > $headerCount) {
                $row = array_slice($row, 0, $headerCount);
            }

            /** @var array<string, string|null> $assoc */
            $assoc = [];
            foreach ($headers as $index => $header) {
                $assoc[$header] = isset($row[$index]) ? (string) $row[$index] : '';
            }
            $rows[] = $assoc;
        }

        return $rows;
    }

    /**
     * @param  list<string>  $row
     */
    private function matrixRowIsEmpty(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readCsv(string $filePath): array
    {
        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Could not open file: {$filePath}");
        }

        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $headerRow = fgetcsv($handle, escape: '');
        if ($headerRow === false) {
            fclose($handle);

            return [];
        }

        /** @var list<string> $headers */
        $headers = array_map(static fn ($column) => trim((string) $column), $headerRow);
        $headers = $this->ensureUniqueHeaders($headers);
        $headerCount = count($headers);

        $rows = [];
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if ($row === [null] || $row === []) {
                continue;
            }

            if (count($row) !== $headerCount) {
                continue;
            }

            /** @var array<string, string|null> $assoc */
            $assoc = [];
            foreach ($headers as $index => $header) {
                $assoc[$header] = isset($row[$index]) ? (string) $row[$index] : '';
            }

            $rows[] = $assoc;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param  list<string>  $headers
     * @return list<string>
     */
    private function ensureUniqueHeaders(array $headers): array
    {
        $seen = [];
        $unique = [];

        foreach ($headers as $index => $header) {
            $label = $header !== '' ? $header : 'Column '.($index + 1);
            $base = $label;
            $suffix = 2;
            while (isset($seen[strtolower($label)])) {
                $label = $base.' ('.$suffix.')';
                $suffix++;
            }
            $seen[strtolower($label)] = true;
            $unique[] = $label;
        }

        return $unique;
    }

    /**
     * @param  list<string>  $headers
     */
    private function detectProfile(array $headers): string
    {
        $normalized = array_map(static fn (string $header) => strtolower(trim($header)), $headers);

        $hasOriginal = in_array('original description', $normalized, true);
        $hasSubcategory = in_array('subcategory', $normalized, true)
            || in_array('sub category', $normalized, true)
            || in_array('sub-category', $normalized, true);
        $hasTransactionDate = in_array('transaction date', $normalized, true);

        if ($hasOriginal && ($hasSubcategory || $hasTransactionDate)) {
            return 'macquarie';
        }

        return 'generic';
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     * @param  list<string>  $headers
     * @param  array<string, string|null>  $mapping
     * @return list<array<string, mixed>>
     */
    private function extractEntries(array $rows, array $headers, string $profile, string $bankName, array $mapping): array
    {
        $dateCol = $mapping['date'] ?? null;
        $descCol = $mapping['description'] ?? null;
        $debitCol = $mapping['debit'] ?? null;
        $creditCol = $mapping['credit'] ?? null;
        $amountCol = $mapping['amount'] ?? null;
        $refCol = $mapping['reference'] ?? null;
        $payeeCol = $mapping['payee'] ?? null;
        $balanceCol = $mapping['balance'] ?? null;
        $categoryCol = $this->findColumn($headers, self::CATEGORY_COLUMNS);
        $subcategoryCol = $this->findColumn($headers, self::SUBCATEGORY_COLUMNS);
        $originalDescCol = $this->findColumn($headers, self::ORIGINAL_DESCRIPTION_COLUMNS);

        if ($profile === 'macquarie' && $originalDescCol !== null) {
            // Prefer Original Description over the shortened Details column.
            $descCol = $originalDescCol;
        }

        $entries = [];

        foreach ($rows as $row) {
            $date = $this->parseDate($row[$dateCol] ?? null);
            if ($date === null) {
                continue;
            }

            $description = trim((string) ($descCol !== null ? ($row[$descCol] ?? '') : ''));
            $reference = $refCol !== null ? trim((string) ($row[$refCol] ?? '')) : null;
            if ($reference === null || $reference === '' || in_array(strtolower($reference), ['nan', 'none'], true)) {
                $reference = null;
            }

            $payee = $payeeCol !== null ? trim((string) ($row[$payeeCol] ?? '')) : null;
            if ($payee === null || $payee === '' || in_array(strtolower($payee), ['nan', 'none'], true)) {
                $payee = null;
            }

            $amount = $this->resolveAmount(
                $row,
                $headers,
                (string) $dateCol,
                $debitCol,
                $creditCol,
                $amountCol,
                array_filter([
                    $descCol,
                    $originalDescCol,
                    $refCol,
                    $payeeCol,
                    $balanceCol,
                    $categoryCol,
                    $subcategoryCol,
                ])
            );
            if ($amount === 0.0 && $description === '') {
                continue;
            }

            $meta = ['bank_profile' => $profile];
            if ($bankName !== '') {
                $meta['bank_name'] = $bankName;
            }

            if ($balanceCol !== null) {
                $rawBalance = $row[$balanceCol] ?? null;
                if ($this->hasCsvValue($rawBalance)) {
                    $meta['balance_after'] = round($this->parseAmount($rawBalance), 2);
                }
            }

            if ($categoryCol !== null) {
                $category = trim((string) ($row[$categoryCol] ?? ''));
                if ($category !== '' && ! in_array(strtolower($category), ['nan', 'none'], true)) {
                    $meta['category'] = $category;
                }
            }

            if ($subcategoryCol !== null) {
                $subcategory = trim((string) ($row[$subcategoryCol] ?? ''));
                if ($subcategory !== '' && ! in_array(strtolower($subcategory), ['nan', 'none'], true)) {
                    $meta['subcategory'] = $subcategory;
                }
            }

            if ($originalDescCol !== null && $descCol !== $originalDescCol) {
                $original = trim((string) ($row[$originalDescCol] ?? ''));
                if ($original !== '' && ! in_array(strtolower($original), ['nan', 'none'], true)) {
                    $meta['original_description'] = $original;
                }
            }

            $entries[] = [
                'date' => $date,
                'amount' => round($amount, 2),
                'description' => $description !== '' ? $description : 'Transaction',
                'transaction_type' => $amount >= 0 ? 'credit' : 'debit',
                'reference' => $reference,
                'payee' => $payee,
                'meta' => $meta,
            ];
        }

        return $entries;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $candidates
     */
    private function findColumn(array $headers, array $candidates): ?string
    {
        $lookup = [];
        foreach ($headers as $header) {
            $lookup[strtolower(trim($header))] = $header;
        }

        foreach ($candidates as $candidate) {
            if (isset($lookup[$candidate])) {
                return $lookup[$candidate];
            }
        }

        // Longer aliases first so "transaction date" wins over bare "date" substrings.
        $ordered = $candidates;
        usort($ordered, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($ordered as $candidate) {
            if (strlen($candidate) < 5) {
                continue;
            }

            foreach ($lookup as $normalized => $original) {
                // Header must contain the alias (e.g. "aud amount" contains "amount").
                // Do not reverse-match: that maps bare "Amount" onto "debit amount" / "credit amount".
                if (str_contains($normalized, $candidate)) {
                    return $original;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, string|null>>  $sample
     * @return array{date: float, amount: float, description: float, balance: float}
     */
    private function scoreColumnContent(array $sample, string $header): array
    {
        $dateHits = 0;
        $amountHits = 0;
        $textHits = 0;
        $balanceish = 0;
        $total = 0;

        foreach ($sample as $row) {
            $value = trim((string) ($row[$header] ?? ''));
            if ($value === '') {
                continue;
            }
            $total++;

            if ($this->parseDate($value) !== null) {
                $dateHits++;
            }

            $normalized = str_replace([',', ' ', '$', '€', '£', '₹', '(', ')'], '', $value);
            if ($normalized !== '' && is_numeric($normalized)) {
                $amountHits++;
                $abs = abs((float) $normalized);
                if ($abs >= 100) {
                    $balanceish++;
                }
            } elseif (mb_strlen($value) >= 3 && ! is_numeric($normalized)) {
                $textHits++;
            }
        }

        if ($total === 0) {
            return ['date' => 0.0, 'amount' => 0.0, 'description' => 0.0, 'balance' => 0.0];
        }

        return [
            'date' => $dateHits / $total,
            'amount' => $amountHits / $total,
            'description' => $textHits / $total,
            'balance' => $balanceish / $total,
        ];
    }

    /**
     * @param  array<string, array{date: float, amount: float, description: float, balance: float}>  $scores
     * @param  array<string, string|null>  $used
     */
    private function bestUnusedHeader(array $scores, array $used, string $field): ?string
    {
        $usedHeaders = array_filter($used);
        $best = null;
        $bestScore = 0.35;

        foreach ($scores as $header => $scoreSet) {
            if (in_array($header, $usedHeaders, true)) {
                continue;
            }

            $score = $scoreSet[$field] ?? 0.0;
            if ($field === 'description') {
                // Prefer text-heavy columns that are not mostly numeric/date.
                $score = ($scoreSet['description'] ?? 0) - (($scoreSet['date'] ?? 0) * 0.5) - (($scoreSet['amount'] ?? 0) * 0.4);
                $bestScore = 0.2;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $header;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, string|null>  $row
     * @param  list<string>  $headers
     * @param  list<string|null>  $excludedColumns
     */
    private function resolveAmount(
        array $row,
        array $headers,
        string $dateCol,
        ?string $debitCol,
        ?string $creditCol,
        ?string $amountCol,
        array $excludedColumns = []
    ): float {
        if ($debitCol !== null && $creditCol !== null) {
            $debit = $this->parseAmount($row[$debitCol] ?? null);
            $credit = $this->parseAmount($row[$creditCol] ?? null);

            if ($debit !== 0.0 && $credit === 0.0) {
                return -abs($debit);
            }

            if ($credit !== 0.0 && $debit === 0.0) {
                return abs($credit);
            }

            return $credit - $debit;
        }

        if ($amountCol !== null) {
            return $this->parseAmount($row[$amountCol] ?? null);
        }

        if ($debitCol !== null) {
            return -abs($this->parseAmount($row[$debitCol] ?? null));
        }

        if ($creditCol !== null) {
            return abs($this->parseAmount($row[$creditCol] ?? null));
        }

        $excluded = array_fill_keys(array_filter([$dateCol, $debitCol, $creditCol, $amountCol, ...$excludedColumns]), true);

        foreach ($headers as $header) {
            if (isset($excluded[$header])) {
                continue;
            }

            $value = $row[$header] ?? null;
            if ($value !== null && $value !== '' && is_numeric(str_replace([',', ' '], '', (string) $value))) {
                return $this->parseAmount($value);
            }
        }

        return 0.0;
    }

    private function hasCsvValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' && ! in_array(strtolower($trimmed), ['nan', 'none'], true);
    }

    private function parseAmount(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $original = (string) $value;
        $normalized = str_replace([',', ' ', '$', '€', '£', '₹'], '', trim($original));
        $normalized = str_replace(['(', ')'], '', $normalized);

        if ($normalized === '' || ! is_numeric($normalized)) {
            return 0.0;
        }

        $amount = (float) $normalized;

        if (str_contains($original, '(') || str_starts_with(trim($original), '-') || str_ends_with(trim($original), '-')) {
            return -abs($amount);
        }

        return $amount;
    }

    private function parseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $stringValue = trim((string) $value);
        if ($stringValue === '') {
            return null;
        }

        // Drop a trailing time so "01/09/2025 00:00:00" still matches date formats.
        if (preg_match('/^(\d{1,4}[\/\-]\d{1,2}[\/\-]\d{1,4})\s+\d{1,2}:\d{2}(?::\d{2})?$/', $stringValue, $matches) === 1) {
            $stringValue = $matches[1];
        }

        foreach (self::DATE_FORMATS as $format) {
            if (! Carbon::hasFormat($stringValue, $format)) {
                continue;
            }

            try {
                return Carbon::createFromFormat($format, $stringValue)->format('Y-m-d');
            } catch (InvalidFormatException) {
                continue;
            }
        }

        // Carbon::parse() treats slash dates as US m/d/Y — never use it for those.
        if (str_contains($stringValue, '/')) {
            return null;
        }

        // Pure numerics are amounts (or unformatted Excel serials), not free-form dates.
        $numericProbe = str_replace([',', ' '], '', $stringValue);
        if ($numericProbe !== '' && is_numeric($numericProbe)) {
            return null;
        }

        try {
            return Carbon::parse($stringValue)->format('Y-m-d');
        } catch (InvalidFormatException|\Exception) {
            return null;
        }
    }
}
