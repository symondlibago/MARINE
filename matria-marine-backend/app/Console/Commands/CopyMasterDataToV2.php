<?php

namespace App\Console\Commands;

use App\Support\Books;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Give the new company its master data — who and what, never what happened.
 *
 * MATRIA MARINE SERVICES (S) PTE LTD starts with no documents at all: no
 * enquiries, no invoices, no stock movements, and crucially no document
 * counters, so its first invoice is numbered 000001. What it does start with
 * is the same customers, the same vendors, the same chart of accounts, the
 * same ships and the same provision catalogue — because none of that changed
 * when the company was re-registered.
 *
 * WHAT MAKES IT SAFE TO RUN
 *
 *   - It only ever INSERTs, and only into v2. Nothing reads v1 except to copy
 *     out of it, and nothing in v1 is written at any point.
 *   - It refuses when the two books resolve to the same database, which is the
 *     one mistake that would write the old company's own rows back over
 *     themselves.
 *   - It SKIPS any table v2 already holds rows in, so it can be run as often
 *     as you like and will only ever fill what is empty. That matters because
 *     v2 is part-full before this runs: the migrations insert the chart of
 *     accounts and the inventory seeder creates the catalogue, so a blanket
 *     copy would double both.
 *   - --dry-run reports exactly what it would copy and writes nothing.
 *   - Every table is copied inside one transaction, so a failure halfway
 *     leaves v2 as empty as it started rather than half-populated.
 */
class CopyMasterDataToV2 extends Command
{
    protected $signature = 'books:copy-master
                            {--dry-run : Report what would be copied, write nothing}';

    protected $description = "Copy the master data — customers, vendors, accounts, catalogue — into the new company's books";

    /**
     * The tables to copy, in the order they must be inserted.
     *
     * Order is foreign keys: a provision item points at a category and a
     * vessel, so those go first. Anything not listed here is deliberately left
     * behind — see the class note.
     *
     * `blank` names columns to null out on the way across. The provision
     * catalogue carries prices, stock and usage history that belong to the old
     * company's trading; the new company gets the item, not the figures.
     *
     * @var array<string, array<string>>
     */
    private const TABLES = [
        'accounts' => [],
        'customers' => [],
        'vendors' => [],
        'payroll_settings' => [],
        'payroll_employees' => [],
        'provision_vessels' => [],
        'provision_categories' => [],
        'provision_items' => ['unit_price', 'baseline_consumption', 'baseline_period_days', 'manual_target'],
        'provision_crew' => [],
        'provision_suppliers' => [],
    ];

    /** Columns forced to zero rather than null, because the schema requires a value. */
    private const ZEROED = [
        'provision_items' => ['current_stock'],
    ];

    private const CHUNK = 500;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $from = Books::connection(Books::V1);
        $to = Books::connection(Books::V2);

        $this->line("  from  <fg=yellow>{$from}</>  ".$this->describe($from));
        $this->line("  to    <fg=yellow>{$to}</>  ".$this->describe($to));
        $this->newLine();

        if (! $this->booksAreSeparate($from, $to)) {
            return self::FAILURE;
        }

        $copied = $dry ? $this->report($from, $to) : $this->copy($from, $to);

        $this->newLine();
        $this->line(sprintf(
            '  <fg=green>%s</> %s rows across %d tables.',
            $dry ? 'Would copy' : 'Copied',
            number_format($copied),
            count(self::TABLES)
        ));

        if ($dry) {
            $this->newLine();
            $this->comment('  Nothing was written. Run again without --dry-run.');
        } else {
            $this->newLine();
            $this->comment('  Documents, stock movements and counters were NOT copied — v2 numbers from 000001.');
        }

        return self::SUCCESS;
    }

    /**
     * The two books must be two databases.
     *
     * Pointed at one, every "copy" would insert the old company's own rows
     * back into the table it read them from — doubling 7,529 vendors and
     * breaking every document that points at one. It is the single mistake
     * worth refusing outright rather than reporting afterwards.
     */
    private function booksAreSeparate(string $from, string $to): bool
    {
        $same = collect(['host', 'port', 'database'])
            ->every(fn ($key) => config("database.connections.{$from}.{$key}") === config("database.connections.{$to}.{$key}"));

        if ($same) {
            $this->error('  Both books resolve to the SAME database. Nothing was touched.');
            $this->newLine();
            $this->line('  Set DB2_HOST, DB2_PORT, DB2_DATABASE, DB2_USERNAME and DB2_PASSWORD');
            $this->line('  to the second database before running this.');

            return false;
        }

        return true;
    }

    /** @return int rows that would be copied */
    private function report(string $from, string $to): int
    {
        $total = 0;

        foreach (array_keys(self::TABLES) as $table) {
            if (! $this->bothHave($from, $to, $table)) {
                continue;
            }

            $count = DB::connection($from)->table($table)->count();
            $already = DB::connection($to)->table($table)->count();

            if ($already > 0) {
                $this->line(sprintf(
                    '  %-26s %7s  <fg=yellow>skipped — v2 already holds %s</>',
                    $table,
                    number_format($count),
                    number_format($already)
                ));

                continue;
            }

            $total += $count;
            $this->line(sprintf('  %-26s %7s', $table, number_format($count)));
        }

        return $total;
    }

    /** @return int rows copied */
    private function copy(string $from, string $to): int
    {
        $total = 0;

        DB::connection($to)->transaction(function () use ($from, $to, &$total) {
            foreach (self::TABLES as $table => $blank) {
                if (! $this->bothHave($from, $to, $table)) {
                    $this->line(sprintf('  %-26s <fg=gray>skipped — not on both books</>', $table));

                    continue;
                }

                // A table v2 already holds is left alone.
                //
                // Two things fill v2 before this command runs: the migrations,
                // which insert the chart of accounts, and the inventory
                // seeder, which creates the vessel, the categories and the 879
                // items. Copying on top of either would double them — 1,758
                // items, 58 categories — and nothing downstream would notice
                // until somebody counted stock against a catalogue listing
                // everything twice.
                //
                // Checked per table rather than once, because v2 is part-full
                // by design at this point: empty of customers and vendors,
                // already holding its catalogue.
                $already = DB::connection($to)->table($table)->count();

                if ($already > 0) {
                    $this->line(sprintf(
                        '  %-26s %7s  <fg=yellow>skipped — v2 already holds %s</>',
                        $table,
                        number_format(DB::connection($from)->table($table)->count()),
                        number_format($already)
                    ));

                    continue;
                }

                $rows = 0;

                DB::connection($from)->table($table)->orderBy('id')->chunk(self::CHUNK, function ($chunk) use ($to, $table, $blank, &$rows) {
                    $batch = $chunk->map(function ($row) use ($table, $blank) {
                        $row = (array) $row;

                        foreach ($blank as $column) {
                            if (array_key_exists($column, $row)) {
                                $row[$column] = null;
                            }
                        }

                        foreach (self::ZEROED[$table] ?? [] as $column) {
                            if (array_key_exists($column, $row)) {
                                $row[$column] = 0;
                            }
                        }

                        return $row;
                    })->all();

                    DB::connection($to)->table($table)->insert($batch);
                    $rows += count($batch);
                });

                $total += $rows;
                $this->line(sprintf('  %-26s %7s  <fg=green>copied</>', $table, number_format($rows)));
            }
        });

        return $total;
    }

    /**
     * Both books must have the table before anything is copied into it.
     *
     * v2 is migrated from the same codebase so it should, but a copy run
     * against a half-migrated database would fail partway and leave the rest
     * untouched — better to say which table is missing than to stop on a SQL
     * error nobody can read.
     */
    private function bothHave(string $from, string $to, string $table): bool
    {
        return DB::connection($from)->getSchemaBuilder()->hasTable($table)
            && DB::connection($to)->getSchemaBuilder()->hasTable($table);
    }

    private function describe(string $connection): string
    {
        $host = config("database.connections.{$connection}.host");
        $database = config("database.connections.{$connection}.database");

        return "({$host} / {$database})";
    }
}
