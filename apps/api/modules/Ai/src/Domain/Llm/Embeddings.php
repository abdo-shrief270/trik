<?php

declare(strict_types=1);

namespace Modules\Ai\Domain\Llm;

/** Vectors for texts, in the order given, each of unit length (so a dot product is the cosine similarity). */
final readonly class Embeddings
{
    /** @param list<list<float>> $vectors */
    public function __construct(public string $model, public array $vectors, public int $tokens = 0) {}
}
