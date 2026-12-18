<?php

declare(strict_types=1);

namespace Modules\Channels\Domain\Meta;

/** A Facebook Page the person who signed in manages, with its Instagram professional account if one is linked. */
final readonly class MetaPage
{
    public function __construct(
        public string $id,
        public string $name,
        public string $accessToken,
        public ?string $instagramId,
        public ?string $instagramUsername,
    ) {}

    /** @return array{id: string, name: string, instagram: array{id: string, username: string|null}|null} no token */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'instagram' => $this->instagramId === null ? null : ['id' => $this->instagramId, 'username' => $this->instagramUsername],
        ];
    }
}
