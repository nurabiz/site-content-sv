<?php

declare(strict_types=1);

namespace NuraBiz\SiteContent\GraphQl;

use GraphQL\Error\UserError;
use NuraBiz\SiteContent\Dto\NewsListQuery;
use NuraBiz\SiteContent\Repository\NewsRepository;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Autoconfigure(public: true)]
final readonly class NewsQueries
{
    public function __construct(
        private NewsRepository $news,
        private ValidatorInterface $validator,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     */
    public function list(array $args): array
    {
        $query = new NewsListQuery(
            limit: $args['limit'],
            offset: $args['offset'],
            valid: $args['valid'] ?? null,
            client_type: $args['client_type'] ?? null,
            created_from: $args['created_from'] ?? null,
            created_to: $args['created_to'] ?? null,
            header: $args['header'] ?? null,
            locale: $args['locale'] ?? null,
        );

        $violations = $this->validator->validate($query);
        if (\count($violations) > 0) {
            $messages = [];
            foreach ($violations as $violation) {
                $messages[] = $violation->getPropertyPath().': '.$violation->getMessage();
            }

            throw new UserError(implode(' ', $messages));
        }

        return array_map(self::formatDates(...), $this->news->list($query));
    }

    public function find(int $id, ?string $locale = null): ?array
    {
        $news = $this->news->find($id, $locale);

        return null === $news ? null : self::formatDates($news);
    }

    private static function formatDates(array $news): array
    {
        $timezone = new \DateTimeZone('UTC');
        foreach (['created_at', 'start_at', 'finish_at'] as $field) {
            if (null !== $news[$field]) {
                $news[$field] = new \DateTimeImmutable($news[$field], $timezone);
            }
        }

        foreach ($news['locales'] as &$content) {
            $content['created_at'] = new \DateTimeImmutable($content['created_at'], $timezone);
            $content['updated_at'] = new \DateTimeImmutable($content['updated_at'], $timezone);
        }
        unset($content);

        return $news;
    }
}
