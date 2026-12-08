<?php

declare(strict_types=1);

namespace NuraBiz\SiteContent\Dto;

use NuraBiz\SiteContent\Repository\LocalesRepository;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class NewsListQuery
{
    public const int MAX_LIMIT = 100;

    public function __construct(
        #[Assert\Range(min: 0, max: self::MAX_LIMIT)]
        public int $limit = 20,
        #[Assert\PositiveOrZero]
        public int $offset = 0,
        public ?bool $valid = null,
        public ?int $client_type = null,
        /** Inclusive lower bound for created_at, Y-m-d. */
        #[Assert\Date]
        public ?string $created_from = null,
        /** Inclusive upper bound for created_at, Y-m-d. */
        #[Assert\Date]
        public ?string $created_to = null,
        /** Case-insensitive substring of the header (in $locale when set, otherwise in any locale). */
        #[Assert\Length(max: 250, countUnit: Assert\Length::COUNT_CODEPOINTS)]
        public ?string $header = null,
        /** When set, only news with a non-empty header or text in this locale; its header and text are returned flat. */
        #[Assert\Choice(choices: LocalesRepository::LIST)]
        public ?string $locale = null,
    ) {
    }

    #[Assert\Callback]
    public function validateCreatedRange(ExecutionContextInterface $context): void
    {
        if (null !== $this->created_from && null !== $this->created_to && $this->created_from > $this->created_to) {
            $context->buildViolation('created_from must not be later than created_to.')
                ->atPath('created_from')
                ->addViolation();
        }
    }
}
