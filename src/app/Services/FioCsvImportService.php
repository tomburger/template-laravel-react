<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class FioCsvImportService
{
    private const FIELDS = [
        'ID pohybu' => 'external_id',
        'Datum' => 'paid_at',
        'Objem' => 'amount',
        'Měna' => 'currency',
        'Protiúčet' => 'counterparty_account',
        'Název protiúčtu' => 'counterparty_name',
        'Kód banky' => 'counterparty_bank_code',
        'Název banky' => 'counterparty_bank_name',
        'KS' => 'constant_symbol',
        'VS' => 'variable_symbol',
        'SS' => 'specific_symbol',
        'Uživatelská identifikace' => 'user_identification',
        'Zpráva pro příjemce' => 'message',
        'Typ' => 'transaction_type',
        'Provedl' => 'executed_by',
        'Upřesnění' => 'details',
        'Komentář' => 'comment',
        'BIC' => 'counterparty_bic',
        'ID pokynu' => 'instruction_id',
        'Reference plátce' => 'payer_reference',
    ];

    private const LIMITS = [
        'counterparty_account' => 255, 'counterparty_name' => 255,
        'counterparty_bank_code' => 10, 'counterparty_bank_name' => 255,
        'user_identification' => 255, 'message' => 140, 'transaction_type' => 255,
        'executed_by' => 50, 'details' => 255, 'comment' => 255,
        'counterparty_bic' => 11, 'payer_reference' => 255,
    ];

    public function import(UploadedFile $file): array
    {
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            throw new RuntimeException('Unable to read the uploaded CSV.');
        }
        if (! preg_match('//u', $contents)) {
            throw ValidationException::withMessages(['file' => 'The CSV must be encoded as UTF-8.']);
        }
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        $stream = fopen('php://temp', 'w+');
        if ($stream === false || fwrite($stream, $contents) !== strlen($contents)) {
            throw new RuntimeException('Unable to read the uploaded CSV.');
        }

        try {
            rewind($stream);
            $header = null;
            $rows = [];
            $line = 1;
            while (($offset = ftell($stream)) !== false && ($values = fgetcsv($stream, null, ';', '"', '')) !== false) {
                $nextOffset = ftell($stream);
                if ($nextOffset === false) {
                    throw new RuntimeException('Unable to read the uploaded CSV.');
                }
                $rowLine = $line;
                $raw = substr($contents, $offset, $nextOffset - $offset);
                $line += substr_count($raw, "\n");
                if ($values === [null]) {
                    continue;
                }
                if ($header === null) {
                    if (trim((string) $values[0]) !== 'ID pohybu') {
                        continue;
                    }
                    if (! $this->validCsvRow($raw)) {
                        throw ValidationException::withMessages(['file' => 'The CSV header has invalid quoting.']);
                    }
                    $header = $this->header($values);
                    continue;
                }
                if (count($rows) >= 10000) {
                    throw ValidationException::withMessages(['file' => 'The CSV may contain at most 10,000 transaction rows.']);
                }
                if (count($values) === count($header) + 1 && end($values) === '') {
                    array_pop($values);
                }
                $rows[] = ['line' => $rowLine, 'values' => $values, 'malformed' => ! $this->validCsvRow($raw)];
            }
        } finally {
            fclose($stream);
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'The Fio transaction header was not found.']);
        }

        return DB::transaction(function () use ($header, $rows) {
            PaymentProcessingLock::acquire();
            $result = ['imported' => 0, 'duplicates' => 0, 'errors' => []];
            foreach ($rows as $row) {
                try {
                    if ($row['malformed']) {
                        throw new InvalidArgumentException('Invalid CSV quoting; subsequent lines may be part of this row.');
                    }
                    if (count($row['values']) !== count($header)) {
                        throw new InvalidArgumentException('Invalid CSV column count.');
                    }
                    $payment = $this->payment(array_combine($header, $row['values']));
                } catch (InvalidArgumentException $exception) {
                    $result['errors'][] = ['line' => $row['line'], 'message' => $exception->getMessage()];
                    continue;
                }

                $existing = DB::table('payments')->where('external_id', $payment['external_id'])->lockForUpdate()->first();
                if ($existing) {
                    if ($this->matches($existing, $payment)) {
                        $result['duplicates']++;
                    } else {
                        $result['errors'][] = ['line' => $row['line'], 'message' => 'Transaction ID already exists with different details.'];
                    }
                    continue;
                }
                DB::table('payments')->insert($payment + ['source' => 'bank', 'created_at' => now(), 'updated_at' => now()]);
                $result['imported']++;
            }

            return $result;
        });
    }

    private function validCsvRow(string $row): bool
    {
        $state = 'start';
        $length = strlen($row);
        for ($i = 0; $i < $length; $i++) {
            $char = $row[$i];
            if ($state === 'quoted') {
                if ($char === '"' && $i + 1 < $length && $row[$i + 1] === '"') {
                    $i++;
                } elseif ($char === '"') {
                    $state = 'closed';
                }
                continue;
            }
            if ($char === ';') {
                $state = 'start';
            } elseif ($char === "\r" || $char === "\n") {
                if (trim(substr($row, $i), "\r\n") !== '') {
                    return false;
                }
                return true;
            } elseif ($char === '"' && $state === 'start') {
                $state = 'quoted';
            } elseif ($char === '"' || $state === 'closed') {
                return false;
            } else {
                $state = 'plain';
            }
        }

        return $state !== 'quoted';
    }

    private function header(array $values): array
    {
        $fields = [];
        foreach ($values as $index => $value) {
            $name = trim((string) $value);
            if ($name === '' && $index === count($values) - 1) {
                continue;
            }
            if (! isset(self::FIELDS[$name]) || in_array(self::FIELDS[$name], $fields, true)) {
                throw ValidationException::withMessages(['file' => "Unknown or duplicate CSV column: {$name}"]);
            }
            $fields[] = self::FIELDS[$name];
        }
        foreach (['external_id', 'paid_at', 'amount', 'currency', 'transaction_type'] as $required) {
            if (! in_array($required, $fields, true)) {
                throw ValidationException::withMessages(['file' => "Missing required CSV column: {$required}"]);
            }
        }

        return $fields;
    }

    private function payment(array $data): array
    {
        foreach ($data as $field => $value) {
            $value = (string) $value;
            if (str_contains($value, "\0")) {
                throw new InvalidArgumentException("Invalid control character in field: {$field}.");
            }
            if (in_array($field, ['external_id', 'paid_at', 'amount', 'currency', 'constant_symbol', 'variable_symbol', 'specific_symbol', 'instruction_id'], true)) {
                $value = trim($value);
            }
            $data[$field] = trim($value) === '' ? null : $value;
        }

        foreach (['external_id', 'paid_at', 'amount', 'currency', 'transaction_type'] as $field) {
            if ($data[$field] === null) {
                throw new InvalidArgumentException("Required field is empty: {$field}.");
            }
        }
        foreach (['external_id' => 12, 'instruction_id' => 12, 'constant_symbol' => 4, 'variable_symbol' => 10, 'specific_symbol' => 10] as $field => $max) {
            if (isset($data[$field]) && ! preg_match('/^[0-9]{1,'.$max.'}$/D', $data[$field])) {
                throw new InvalidArgumentException("Invalid numeric field: {$field}.");
            }
        }
        $date = DateTimeImmutable::createFromFormat('!d.m.Y', $data['paid_at']);
        if (! $date || $date->format('d.m.Y') !== $data['paid_at'] || (int) $date->format('Y') < 1000) {
            throw new InvalidArgumentException('Invalid transaction date.');
        }
        $data['paid_at'] = $date->format('Y-m-d');
        if (! preg_match('/^-?[0-9]{1,18}(?:,[0-9]{1,6})?$/D', $data['amount'])) {
            throw new InvalidArgumentException('Invalid transaction amount.');
        }
        $data['amount'] = str_replace(',', '.', $data['amount']);
        if (! preg_match('/^[A-Z]{3}$/D', $data['currency'])) {
            throw new InvalidArgumentException('Invalid transaction currency.');
        }
        foreach (self::LIMITS as $field => $max) {
            if (isset($data[$field]) && mb_strlen($data[$field], 'UTF-8') > $max) {
                throw new InvalidArgumentException("Field exceeds {$max} characters: {$field}.");
            }
        }

        return $data;
    }

    private function matches(\stdClass $existing, array $payment): bool
    {
        if ($existing->source !== 'bank') {
            return false;
        }
        foreach ($payment as $field => $value) {
            if ($field === 'amount') {
                if (! BigDecimal::of((string) $existing->amount)->isEqualTo($value)) {
                    return false;
                }
            } elseif ($existing->{$field} !== $value) {
                return false;
            }
        }

        return true;
    }
}
