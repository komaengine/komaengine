<?php

namespace Koma\Plugins\MembersOnly;

use App\Models\Chapter;
use Illuminate\Support\Facades\DB;

/**
 * The plugin's one table: which chapters are members-only. Lookups are kept
 * for the rest of the request, because the access check runs once for the
 * reader and once for every page image.
 */
class MembersOnlyChapters
{
    public const TABLE = 'plugin_members_only_chapters';

    /** @var array<int, bool> */
    private array $known = [];

    public function isMembersOnly(Chapter $chapter): bool
    {
        return $this->known[$chapter->id] ??= DB::table(self::TABLE)->where('chapter_id', $chapter->id)->exists();
    }

    /**
     * The members-only chapters among a list, in one query.
     *
     * @param  iterable<Chapter>  $chapters
     * @return list<int>
     */
    public function membersOnlyIds(iterable $chapters): array
    {
        $ids = collect($chapters)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return [];
        }

        $locked = DB::table(self::TABLE)->whereIn('chapter_id', $ids)->pluck('chapter_id')->map(fn ($id) => (int) $id)->all();

        foreach ($ids as $id) {
            $this->known[$id] = in_array($id, $locked, true);
        }

        return $locked;
    }

    public function set(Chapter $chapter, bool $membersOnly): void
    {
        if ($membersOnly) {
            DB::table(self::TABLE)->insertOrIgnore(['chapter_id' => $chapter->id, 'created_at' => now()]);
        } else {
            DB::table(self::TABLE)->where('chapter_id', $chapter->id)->delete();
        }

        $this->known[$chapter->id] = $membersOnly;
    }

    public function count(): int
    {
        return DB::table(self::TABLE)->count();
    }
}
