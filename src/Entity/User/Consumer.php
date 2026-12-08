<?php

namespace App\Entity\User;

use ApiPlatform\Doctrine\Common\State\PersistProcessor;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\DTO\User\ConsumerEmailChangeDTO;
use App\Entity\User\Address\Address;
use App\Provider\User\ConsumerProfileProvider;
use App\Repository\User\ConsumerRepository;
use App\Security\Voter\ConsumerVoter;
use App\State\User\ConsumerEmailChangeProcessor;
use App\State\User\ConsumerPasswordChangeProcessor;
use App\State\User\ConsumerRegistrationProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ConsumerRepository::class)]
#[ApiResource(
    operations: [
        new Post(
            security: "is_granted('PUBLIC_ACCESS')",
            denormalizationContext: ['groups' => ['consumer:write', 'consumer:password:write']],
            validationContext: ['groups' => ['Default', 'consumer:password:write']],
            processor: ConsumerRegistrationProcessor::class,
            normalizationContext: ['groups' => ['consumer:read']],
        ),
        new Get(
            security: "is_granted('".ConsumerVoter::VIEW."', object)",
            normalizationContext: ['groups' => ['consumer:read']],
        ),
        new Patch(
            uriTemplate: '/consumers/{id}/password',
            security: "is_granted('".ConsumerVoter::EDIT."', object)",
            denormalizationContext: ['groups' => ['consumer:password:write']],
            validationContext: ['groups' => ['consumer:password:write']],
            processor: ConsumerPasswordChangeProcessor::class,
            normalizationContext: ['groups' => ['consumer:read']],
        ),
        new Get(
            uriTemplate: '/me/profile',
            name: 'api_me_profile',
            security: "is_granted('ROLE_CONSUMER')",
            provider: ConsumerProfileProvider::class,
            normalizationContext: ['groups' => ['consumer:profile:read']],
        ),
        new Patch(
            uriTemplate: '/me/profile',
            name: 'api_me_profile_update',
            security: "is_granted('ROLE_CONSUMER')",
            read: true,
            provider: ConsumerProfileProvider::class,
            denormalizationContext: ['groups' => ['consumer:profile:write']],
            validationContext: ['groups' => ['Default', 'consumer:profile:write']],
            processor: PersistProcessor::class,
            normalizationContext: ['groups' => ['consumer:profile:read']],
        ),
        new Patch(
            uriTemplate: '/me/email',
            name: 'api_me_email_change',
            status: 204,
            security: "is_granted('ROLE_CONSUMER')",
            read: true,
            provider: ConsumerProfileProvider::class,
            input: ConsumerEmailChangeDTO::class,
            denormalizationContext: ['groups' => ['consumer:email:change']],
            validationContext: ['groups' => ['consumer:email:change']],
            processor: ConsumerEmailChangeProcessor::class,
            output: false,
        ),
    ],
)]
class Consumer extends User
{
    #[ORM\OneToOne(
        mappedBy: 'consumer',
        targetEntity: Identity::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true
    )]
    #[Groups([
        'consumer:write',
        'consumer:profile:read',
        'consumer:profile:write',
    ])]
    #[Assert\NotNull(message: 'form.identity.required')]
    #[Assert\Valid]
    private ?Identity $identity = null;

    #[ORM\OneToOne(
        mappedBy: 'consumer',
        targetEntity: Address::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true
    )]
    #[Groups([
        'consumer:write',
        'consumer:profile:read',
        'consumer:profile:write',
    ])]
    #[Assert\NotNull(message: 'form.address.required')]
    #[Assert\Valid]
    private ?Address $address = null;

    #[Groups(['consumer:read'])]
    public function getRoles(): array
    {
        return array_unique(array_merge(parent::getRoles(), ['ROLE_CONSUMER']));
    }

    public function getIdentity(): ?Identity
    {
        return $this->identity;
    }

    public function setIdentity(Identity $identity): self
    {
        if ($this->identity === $identity) {
            return $this;
        }

        $this->identity = $identity;

        if ($identity->getConsumer() !== $this) {
            $identity->setConsumer($this);
        }

        return $this;
    }

    public function getAddress(): ?Address
    {
        return $this->address;
    }

    public function setAddress(Address $address): self
    {
        if ($this->address === $address) {
            return $this;
        }

        $this->address = $address;

        if ($address->getConsumer() !== $this) {
            $address->setConsumer($this);
        }

        return $this;
    }
}
