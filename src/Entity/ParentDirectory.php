<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ParentDirectoryRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ParentDirectoryRepository::class)]
class ParentDirectory
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Chemin complet du dossier : « Docs », ou « Docs/album » pour un sous-dossier qui a ses propres droits.
     * 4096 est la longueur maximale d'un chemin sous Linux.
     */
    #[ORM\Column(length: 4096)]
    private ?string $name = null;

    #[ORM\ManyToOne(inversedBy: 'parentDirectories')]
    private ?AccessGroup $ownerRole = null;

    /**
     * Nul si le compte a été supprimé.
     */
    #[ORM\ManyToOne(inversedBy: 'parentDirectories')]
    private ?User $userCreated = null;

    #[ORM\Column]
    private ?bool $isPublic = null;

    /**
     * @var Collection<int, ParentDirectoryPermission>
     */
    #[ORM\OneToMany(targetEntity: ParentDirectoryPermission::class, mappedBy: 'parentDirectory', orphanRemoval: true, cascade: ['persist'])]
    private Collection $parentDirectoryPermissions;

    public function __construct()
    {
        $this->parentDirectoryPermissions = new ArrayCollection();
    }

    /**
     * Mêmes droits, mêmes groupes et même créateur, pour un sous-dossier.
     */
    public function copyFor(string $path): self
    {
        $copy = (new self())
            ->setName($path)
            ->setOwnerRole($this->ownerRole)
            ->setUserCreated($this->userCreated)
            ->setIsPublic((bool) $this->isPublic);

        foreach ($this->parentDirectoryPermissions as $permission) {
            $copy->addParentDirectoryPermission((new ParentDirectoryPermission())
                ->setRole($permission->getRole())
                ->setRead((bool) $permission->isRead())
                ->setWrite((bool) $permission->isWrite()));
        }

        return $copy;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getOwnerRole(): ?AccessGroup
    {
        return $this->ownerRole;
    }

    public function setOwnerRole(?AccessGroup $ownerRole): static
    {
        $this->ownerRole = $ownerRole;

        return $this;
    }

    public function getUserCreated(): ?User
    {
        return $this->userCreated;
    }

    public function setUserCreated(?User $userCreated): static
    {
        $this->userCreated = $userCreated;

        return $this;
    }

    public function isPublic(): ?bool
    {
        return $this->isPublic;
    }

    public function setIsPublic(bool $isPublic): static
    {
        $this->isPublic = $isPublic;

        return $this;
    }

    /**
     * @return Collection<int, ParentDirectoryPermission>
     */
    public function getParentDirectoryPermissions(): Collection
    {
        return $this->parentDirectoryPermissions;
    }

    public function addParentDirectoryPermission(ParentDirectoryPermission $parentDirectoryPermission): static
    {
        if (!$this->parentDirectoryPermissions->contains($parentDirectoryPermission)) {
            $this->parentDirectoryPermissions->add($parentDirectoryPermission);
            $parentDirectoryPermission->setParentDirectory($this);
        }

        return $this;
    }

    public function removeParentDirectoryPermission(ParentDirectoryPermission $parentDirectoryPermission): static
    {
        // set the owning side to null (unless already changed)
        if ($this->parentDirectoryPermissions->removeElement($parentDirectoryPermission) && $parentDirectoryPermission->getParentDirectory() === $this) {
            $parentDirectoryPermission->setParentDirectory(null);
        }

        return $this;
    }
}
