<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Llm;

use Modules\Ai\Domain\HashingEmbedder;
use Modules\Ai\Domain\Llm\Embeddings;

/** The local embedding every adapter uses until one with an embeddings API is added (Anthropic has none). */
trait LocalEmbeddings
{
    /** @param list<string> $texts */
    public function embed(array $texts): Embeddings
    {
        return new Embeddings(HashingEmbedder::MODEL, array_values(array_map(fn (string $t): array => HashingEmbedder::embed($t), $texts)));
    }
}
