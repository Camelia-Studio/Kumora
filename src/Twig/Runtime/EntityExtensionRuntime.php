<?php

declare(strict_types=1);

namespace App\Twig\Runtime;

use App\Entity\ParentDirectory;
use App\Service\DirectoryAccess;
use Twig\Extension\RuntimeExtensionInterface;

class EntityExtensionRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private readonly DirectoryAccess $access
    ) {
    }

    public function getParentDir(string $value): ?ParentDirectory
    {
        return $this->access->find($value);
    }

    public function canEditPermissions(?ParentDirectory $directory): bool
    {
        return $this->access->canEditPermissions($directory);
    }
}
