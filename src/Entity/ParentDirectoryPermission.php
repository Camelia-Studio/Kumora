<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ParentDirectoryPermissionRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ParentDirectoryPermissionRepository::class)]
class ParentDirectoryPermission
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'parentDirectoryPermissions')]
    private ?AccessGroup $role = null;

    // « read » et « write » sont des mots réservés de MySQL : les accents graves font échapper ces noms par Doctrine
    #[ORM\Column(name: '`read`')]
    private ?bool $read = null;

    #[ORM\Column(name: '`write`')]
    private ?bool $write = null;

    #[ORM\ManyToOne(inversedBy: 'parentDirectoryPermissions')]
    #[ORM\JoinColumn(nullable: false)]
    private ?ParentDirectory $parentDirectory = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRole(): ?AccessGroup
    {
        return $this->role;
    }

    public function setRole(?AccessGroup $role): static
    {
        $this->role = $role;

        return $this;
    }

    public function isRead(): ?bool
    {
        return $this->read;
    }

    public function setRead(bool $read): static
    {
        $this->read = $read;

        return $this;
    }

    public function isWrite(): ?bool
    {
        return $this->write;
    }

    public function setWrite(bool $write): static
    {
        $this->write = $write;

        return $this;
    }

    public function getParentDirectory(): ?ParentDirectory
    {
        return $this->parentDirectory;
    }

    public function setParentDirectory(?ParentDirectory $parentDirectory): static
    {
        $this->parentDirectory = $parentDirectory;

        return $this;
    }
}
