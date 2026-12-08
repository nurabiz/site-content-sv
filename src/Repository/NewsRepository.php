<?php

declare(strict_types=1);

namespace NuraBiz\SiteContent\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use NuraBiz\SiteContent\Dto\NewsDto;
use NuraBiz\SiteContent\Dto\NewsListQuery;

final readonly class NewsRepository
{
    public function __construct(
        private Connection $connection,
        private LocalesRepository $locales,
    ) {
    }

    public function save(NewsDto $dto, ?int $id = null): ?array
    {
        return $this->connection->transactional(function () use ($dto, $id): ?array {
            $news = [
                'valid' => $dto->valid,
                'userid' => $dto->userid,
                'client_type' => $dto->client_type,
                'start_at' => $dto->start_at,
                'finish_at' => $dto->finish_at,
                'image' => $dto->image,
            ];
            $types = ['valid' => Types::BOOLEAN];

            if (null === $id) {
                $this->connection->executeStatement(
                    'INSERT INTO news (valid, userid, client_type, start_at, finish_at, image, created_at)
                     VALUES (:valid, :userid, :client_type, :start_at, :finish_at, :image, CURRENT_TIMESTAMP)',
                    $news,
                    $types,
                );
                $id = (int) $this->connection->lastInsertId();
                foreach ($this->locales->list() as $locale) {
                    $this->insertLocale($id, $locale, $dto->locales[$locale] ?? [], $dto->updated_by ?? 0);
                }
            } else {
                if (false === $this->connection->fetchOne('SELECT id FROM news WHERE id = ? FOR UPDATE', [$id])) {
                    return null;
                }

                $this->connection->update('news', $news, ['id' => $id], $types);
                $this->updateLocales($id, $dto);
            }

            return $this->load($id) ?? throw new \LogicException('The saved news could not be read.');
        });
    }

    public function find(int $id, ?string $locale = null): ?array
    {
        if (null !== $locale) {
            $locale = strtolower($locale);
            if (!$this->locales->contains($locale)) {
                return null;
            }
        }

        return $this->connection->transactional(fn (): ?array => $this->load($id, $locale));
    }

    public function list(NewsListQuery $filter): array
    {
        return $this->connection->transactional(function () use ($filter): array {
            $query = $this->connection->createQueryBuilder()
                ->select('n.id', 'n.valid', 'n.userid', 'n.client_type', 'n.created_at', 'n.start_at', 'n.finish_at', 'n.image')
                ->from('news', 'n')
                ->orderBy('n.start_at', 'DESC')
                ->addOrderBy('n.id', 'DESC')
                ->setMaxResults($filter->limit)
                ->setFirstResult($filter->offset);

            if (null !== $filter->valid) {
                $query->andWhere('n.valid = :valid')->setParameter('valid', $filter->valid, ParameterType::BOOLEAN);
            }
            if (null !== $filter->client_type) {
                $query->andWhere('n.client_type = :client_type')
                    ->setParameter('client_type', $filter->client_type, ParameterType::INTEGER);
            }
            if (null !== $filter->created_from) {
                $query->andWhere('n.created_at >= :created_from')
                    ->setParameter('created_from', $filter->created_from.' 00:00:00');
            }
            if (null !== $filter->created_to) {
                $query->andWhere('n.created_at < :created_to')
                    ->setParameter('created_to', (new \DateTimeImmutable($filter->created_to))->modify('+1 day')->format('Y-m-d 00:00:00'));
            }
            $contentCondition = [];
            if (null !== $filter->locale) {
                $contentCondition[] = "nc.locale = :locale AND (nc.header <> '' OR nc.text <> '')";
                $query->setParameter('locale', $filter->locale);
            }
            if (null !== $filter->header && '' !== trim($filter->header)) {
                $contentCondition[] = 'nc.header LIKE :header';
                $query->setParameter('header', '%'.addcslashes(trim($filter->header), '%_\\').'%');
            }
            if ([] !== $contentCondition) {
                $query->andWhere(sprintf(
                    'EXISTS (SELECT 1 FROM news_content nc WHERE nc.news_id = n.id AND %s)',
                    implode(' AND ', $contentCondition),
                ));
            }

            $news = $query->fetchAllAssociative();
            if ([] === $news) {
                return [];
            }

            $sql = 'SELECT news_id, locale, header, text, created_at, updated_at, updated_by
                    FROM news_content WHERE news_id IN (?)';
            $parameters = [array_column($news, 'id')];
            $types = [ArrayParameterType::INTEGER];
            if (null !== $filter->locale) {
                $sql .= ' AND locale = ?';
                $parameters[] = $filter->locale;
                $types[] = ParameterType::STRING;
            }
            $contents = $this->connection->fetchAllAssociative($sql.' ORDER BY locale', $parameters, $types);
            $byNewsId = [];
            foreach ($contents as $content) {
                $byNewsId[$content['news_id']][] = $content;
            }

            return array_map(
                static function (array $row) use ($byNewsId, $filter): array {
                    $row = self::withLocales($row, $byNewsId[$row['id']] ?? []);
                    if (null !== $filter->locale) {
                        $content = $row['locales'][0] ?? [];
                        $row['locale'] = $filter->locale;
                        $row['header'] = $content['header'] ?? null;
                        $row['text'] = $content['text'] ?? null;
                    }

                    return $row;
                },
                $news,
            );
        });
    }

    private function load(int $id, ?string $locale = null): ?array
    {
        $news = $this->connection->fetchAssociative(
            'SELECT id, valid, userid, client_type, created_at, start_at, finish_at, image FROM news WHERE id = ?',
            [$id],
        );
        if (false === $news) {
            return null;
        }

        $sql = 'SELECT news_id, locale, header, text, created_at, updated_at, updated_by
                FROM news_content WHERE news_id = ?';
        $parameters = [$id];
        if (null !== $locale) {
            $sql .= ' AND locale = ?';
            $parameters[] = $locale;
        }

        $contents = $this->connection->fetchAllAssociative($sql.' ORDER BY locale', $parameters);
        if (null !== $locale && [] === $contents) {
            return null;
        }

        return self::withLocales($news, $contents);
    }

    private static function withLocales(array $news, array $contents): array
    {
        $news['valid'] = null === $news['valid'] ? null : (bool) $news['valid'];
        $news['locales'] = $contents;

        return $news;
    }

    public function delete(int $id): bool
    {
        return 0 !== $this->connection->delete('news', ['id' => $id]);
    }

    private function updateLocales(int $id, NewsDto $dto): void
    {
        if ([] === $dto->locales) {
            return;
        }

        $stored = $this->connection->fetchAllAssociativeIndexed(
            'SELECT locale, header, text FROM news_content WHERE news_id = ? FOR UPDATE',
            [$id],
        );
        foreach ($dto->locales as $locale => $content) {
            if ([] === $content) {
                continue;
            }

            if (!isset($stored[$locale])) {
                $this->insertLocale($id, $locale, $content, $dto->updated_by ?? 0);
                continue;
            }

            $changes = array_filter(
                $content,
                static fn (?string $value, string $field): bool => $stored[$locale][$field] !== $value,
                ARRAY_FILTER_USE_BOTH,
            );
            if ([] === $changes) {
                continue;
            }

            $this->connection->executeStatement(
                'UPDATE news_content
                 SET header = :header, text = :text, updated_at = CURRENT_TIMESTAMP,
                     updated_by = COALESCE(:updated_by, updated_by)
                 WHERE news_id = :news_id AND locale = :locale',
                ($changes + $stored[$locale]) + [
                    'updated_by' => $dto->updated_by,
                    'news_id' => $id,
                    'locale' => $locale,
                ],
            );
        }
    }

    private function insertLocale(int $id, string $locale, array $content, int $updatedBy): void
    {
        $this->connection->insert('news_content', [
            'news_id' => $id,
            'locale' => $locale,
            'header' => $content['header'] ?? null,
            'text' => $content['text'] ?? null,
            'updated_by' => $updatedBy,
        ]);
    }
}
