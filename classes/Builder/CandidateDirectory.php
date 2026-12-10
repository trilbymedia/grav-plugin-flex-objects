<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Builder;

use Grav\Common\Data\Blueprint;
use Grav\Framework\Flex\FlexDirectory;

/**
 * A directory built from a blueprint array that isn't written anywhere yet, so the core normaliser and the doctor
 * can check what the builder is about to save. Never registered with Flex.
 */
final class CandidateDirectory extends FlexDirectory
{
    private ?Blueprint $candidate = null;

    /**
     * @param string $file Where the blueprint would be written (used in messages only).
     * @param array<string, mixed> $blueprint The blueprint as it would be read back from that file.
     * @param array<string, mixed> $siteConfig The site's `user/config/flex/<type>.yaml` settings, merged as for a real directory.
     */
    public function __construct(string $type, string $file, private readonly array $blueprint, private readonly array $siteConfig = [])
    {
        parent::__construct($type, $file, ['enabled' => true]);
    }

    /**
     * @param string $type_view
     * @param string $context
     * @return Blueprint
     */
    protected function getBlueprintInternal(string $type_view = '', string $context = '')
    {
        if ($this->candidate === null) {
            $blueprint = new Blueprint(null, $this->blueprint);
            $blueprint->load();
            $this->candidate = $blueprint;
        }

        return $this->candidate;
    }

    /**
     * Nothing is saved or live yet: the builder shows the fallback through the doctor instead of the site log.
     */
    protected function logUnknownStorage(string $name): void
    {
    }

    /**
     * @param string|null $name
     * @return array
     */
    protected function getDirectoryConfig(?string $name = null): array
    {
        return $this->siteConfig;
    }
}
