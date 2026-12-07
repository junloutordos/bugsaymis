<?php

namespace App\Services\Digest;

use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\Blocks\DigestBlock;
use Throwable;

class BlockRegistry
{
    public static function get(string $key): ?DigestBlock
    {
        $class = config('digests.blocks')[$key] ?? null;

        return $class ? app($class) : null;
    }

    /** @return array<string,DigestBlock> */
    public static function all(): array
    {
        $blocks = [];
        foreach (array_keys(config('digests.blocks')) as $key) {
            $blocks[$key] = static::get($key);
        }

        return $blocks;
    }

    /**
     * Runs the type's blocks in order for one user. A block that returns null is dropped;
     * a block that throws is reported and skipped, so one bad section never loses the digest.
     *
     * @return array<int,array{key:string,label:string,view:string,data:array}>
     */
    public static function buildFor(DigestType $type, User $user, DigestPeriod $period): array
    {
        $sections = [];
        foreach ($type->blocks ?? [] as $key) {
            $block = static::get($key);
            if (! $block) {
                continue;
            }
            try {
                $data = $block->build($user, $period, $type->key);
            } catch (Throwable $e) {
                report($e);
                continue;
            }
            if ($data !== null) {
                $sections[] = ['key' => $block->key(), 'label' => $block->label(), 'view' => $block->view(), 'data' => $data];
            }
        }

        return $sections;
    }
}
