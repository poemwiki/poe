<?php

use App\Models\Author;
use App\Models\Entry;
use App\Models\Poem;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration {
    private const TRANSLATOR_RELATION = 1;
    private const MIGRATION           = '2026_07_11_migrate_poem_translator_id';
    private const BATCH_SIZE          = 500;

    public function up(): void {
        $db       = DB::connection($this->getConnection());
        $lockName = 'translator-backfill:' . sha1($db->getDatabaseName());
        $lock     = $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false);
        if ((int) $lock->acquired !== 1) {
            throw new RuntimeException('A translator backfill is already running.');
        }

        try {
            $counts = $db->transaction(function () use ($db): array {
                $now         = now();
                $entryPrefix = 'translator-backfill:' . bin2hex(random_bytes(16)) . ':';
                $counts      = ['poems' => 0, 'authors' => 0, 'entries' => 0];

                $this->candidates($db)->select('p.id')->chunkById(
                    self::BATCH_SIZE,
                    function ($batch) use ($db, $entryPrefix, $now, &$counts): void {
                        $poems = $this->candidates($db)->whereIn('p.id', $batch->pluck('id'))
                            ->leftJoin('author AS a', function ($join): void {
                                $join->on('a.id', '=', 'p.translator_id')->whereNull('a.deleted_at');
                            })
                            ->select('p.id', 'p.translator', 'p.translator_id', 'p.translator_wikidata_id', 'a.id AS author_id')
                            ->lockForUpdate()
                            ->get();

                        $entryRows = [];
                        $relations = [];
                        $authorIds = [];
                        foreach ($poems as $poem) {
                            $credits = $this->recoverCredits($db, $poem);
                            if ($credits !== []) {
                                $counts['poems']++;
                            }

                            foreach ($credits as $order => $credit) {
                                if (isset($credit['author'])) {
                                    $endType                    = Author::class;
                                    $endId                      = $credit['author'];
                                    $authorIds[(string) $endId] = $endId;
                                    $counts['authors']++;
                                } else {
                                    $endType = Entry::class;
                                    // Map bulk-inserted auto-increment IDs without assuming they are consecutive.
                                    $endId       = $entryPrefix . $poem->id . ':' . $order;
                                    $entryRows[] = ['type' => $endId, 'name' => $credit['name'], 'created_at' => $now, 'updated_at' => $now];
                                    $counts['entries']++;
                                }

                                $relations[] = [
                                    'relation'   => self::TRANSLATOR_RELATION,
                                    'start_type' => Poem::class,
                                    'start_id'   => $poem->id,
                                    'end_type'   => $endType,
                                    'end_id'     => $endId,
                                    'properties' => json_encode(['order' => $order, 'migration' => self::MIGRATION], JSON_THROW_ON_ERROR),
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                            }
                        }

                        if ($authorIds !== []) {
                            $activeAuthorIds = $db->table('author')->whereNull('deleted_at')
                                ->whereIn('id', array_values($authorIds))->lockForUpdate()->pluck('id');
                            if ($activeAuthorIds->count() !== count($authorIds)) {
                                throw new RuntimeException('A legacy translator array refers to a missing or deleted author.');
                            }
                        }

                        if ($entryRows !== []) {
                            $db->table('entry')->insert($entryRows);
                            $entryIds = $db->table('entry')->whereIn('type', array_column($entryRows, 'type'))->pluck('id', 'type');
                            foreach ($relations as &$relation) {
                                if ($relation['end_type'] === Entry::class) {
                                    $relation['end_id'] = $entryIds[$relation['end_id']];
                                }
                            }
                            unset($relation);
                            $db->table('entry')->whereIn('id', $entryIds->values())->update(['type' => 'translator']);
                        }

                        if ($relations !== []) {
                            $db->table('relatable')->insert($relations);
                        }
                    },
                    'p.id',
                    'id',
                );

                return $counts;
            });
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?)', [$lockName], false);
        }

        Log::info('Backfilled poem translator relations.', $counts);
    }

    private function candidates(Connection $db): Builder {
        return $db->table('poem AS p')
            ->whereNull('p.deleted_at')
            ->where(function (Builder $query): void {
                $query->where('p.translator_id', '>', 0)
                    ->orWhere('p.translator_wikidata_id', '>', 0)
                    ->orWhereRaw("TRIM(p.translator) NOT IN ('', '[]', 'null')");
            })
            ->whereNotExists(function (Builder $relation): void {
                $relation->selectRaw('1')->from('relatable AS r')
                    ->whereColumn('r.start_id', 'p.id')
                    ->where('r.start_type', Poem::class)
                    ->where('r.relation', self::TRANSLATOR_RELATION);
            });
    }

    private function recoverCredits(Connection $db, object $poem): array {
        if ($poem->author_id !== null) {
            return [['author' => $poem->author_id]];
        }

        if ($poem->translator !== null && !in_array(strtolower(trim($poem->translator)), ['', 'null'], true)) {
            $list = json_decode($poem->translator);
            if (!is_array($list)) {
                return [['name' => $poem->translator]];
            }
            if ($list !== []) {
                $credits = [];
                foreach ($list as $credit) {
                    if (is_int($credit) && $credit > 0) {
                        $credits['author:' . $credit] = ['author' => $credit];
                    } elseif (is_string($credit) && trim($credit) !== '') {
                        $credits['name:' . $credit] = ['name' => $credit];
                    } else {
                        throw new RuntimeException("Invalid legacy translator array on poem {$poem->id}.");
                    }
                }

                return array_values($credits);
            }
        }

        if ($poem->translator_wikidata_id) {
            $authorIds = $db->table('author')->whereNull('deleted_at')
                ->where('wikidata_id', $poem->translator_wikidata_id)->limit(2)->pluck('id');
            if ($authorIds->count() === 1) {
                return [['author' => $authorIds[0]]];
            }
        }

        if ($poem->translator_wikidata_id || $poem->translator_id) {
            throw new RuntimeException("Cannot resolve the legacy translator credit on poem {$poem->id}.");
        }

        return [];
    }

    public function down(): void {
        throw new LogicException('This data migration requires reviewing the tagged translator relations before reverting.');
    }
};
