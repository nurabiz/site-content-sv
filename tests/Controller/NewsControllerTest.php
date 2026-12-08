<?php

declare(strict_types=1);

namespace NuraBiz\SiteContent\Tests\Controller;

use Doctrine\DBAL\Connection;
use NuraBiz\SiteContent\Tests\WebTestCase;

final class NewsControllerTest extends WebTestCase
{
    public function testRejectsUnsupportedLocale(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/news', [
            'valid' => true,
            'userid' => 17,
            'start_at' => '2026-11-26 12:00:00',
            'locales' => ['ua' => ['header' => 'Новина']],
        ]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testRestNewsListRejectsNegativeOffset(): void
    {
        $client = self::createClient();
        $client->request('GET', '/news?offset=-1');

        self::assertResponseStatusCodeSame(422);
    }

    public function testNewsListRejectsNegativeOffset(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/graphql', ['query' => '{ newsList(offset: -1) { id } }']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'offset: This value should be either positive or zero.',
            $client->getInternalResponse()->toArray()['errors'][0]['message'],
        );
    }

    public function testRestNewsListRejectsInvalidCreatedRange(): void
    {
        $client = self::createClient();

        $client->request('GET', '/news?created_from=2026-13-01');
        self::assertResponseStatusCodeSame(422);

        $client->request('GET', '/news?created_from=2026-11-30&created_to=2026-11-01');
        self::assertResponseStatusCodeSame(422);

        $client->request('GET', '/news?locale=de');
        self::assertResponseStatusCodeSame(422);
    }

    public function testGraphQlNewsListRejectsInvalidCreatedRange(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/graphql', [
            'query' => '{ newsSearch(created_from: "2026-11-30", created_to: "2026-11-01") { id } }',
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'created_from must not be later than created_to.',
            $client->getInternalResponse()->toArray()['errors'][0]['message'],
        );
    }

    public function testNewsListFilters(): void
    {
        self::skipWithoutTestDatabase();

        $client = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $ids = [];
        $create = static function (int $clientType, string $createdAt, string $header) use ($client, $connection, &$ids): int {
            $client->jsonRequest('POST', '/news', [
                'valid' => true,
                'userid' => 17,
                'client_type' => $clientType,
                'start_at' => '2026-11-26 12:00:00',
                'locales' => ['ru' => ['header' => $header]],
            ]);
            self::assertResponseStatusCodeSame(201);
            $id = $client->getInternalResponse()->toArray()['data']['id'];
            $connection->update('news', ['created_at' => $createdAt], ['id' => $id]);

            return $ids[] = $id;
        };

        $marker = 'flt'.bin2hex(random_bytes(4));
        try {
            $first = $create(7001, '2026-11-01 08:00:00', "Акция {$marker} 50%_off");
            $second = $create(7001, '2026-11-15 23:59:59', "Новости {$marker}");
            $third = $create(7002, '2026-11-16 00:00:00', "АКЦИЯ {$marker}");

            $list = static function (array $query) use ($client, $marker): array {
                $client->request('GET', '/news?'.http_build_query($query + ['limit' => 100]));
                self::assertResponseIsSuccessful();

                return array_column($client->getInternalResponse()->toArray()['data'], 'id');
            };

            self::assertEqualsCanonicalizing([$first, $second, $third], $list(['header' => $marker]));
            self::assertEqualsCanonicalizing([$first, $third], $list(['header' => "акция {$marker}"]));
            self::assertSame([$first], $list(['header' => '50%_off']));
            self::assertSame([], $list(['header' => $marker.'%']));
            self::assertEqualsCanonicalizing([$first, $second], $list(['header' => $marker, 'client_type' => 7001]));
            self::assertEqualsCanonicalizing([$first, $second], $list([
                'header' => $marker,
                'created_from' => '2026-11-01',
                'created_to' => '2026-11-15',
            ]));
            self::assertSame([$third], $list(['header' => $marker, 'created_from' => '2026-11-16']));
            self::assertSame([$first], $list(['header' => $marker, 'created_to' => '2026-11-01']));

            // Every news gets an (empty) uk row on create; empty content does not count.
            self::assertSame([], $list(['header' => $marker, 'locale' => 'uk']));
            self::assertNotContains($first, $list(['locale' => 'uk', 'limit' => 100]));
            $client->request('GET', '/news?'.http_build_query(['header' => 'акция '.$marker, 'locale' => 'ru']));
            self::assertResponseIsSuccessful();
            $localized = array_column($client->getInternalResponse()->toArray()['data'], null, 'id');
            self::assertEqualsCanonicalizing([$first, $third], array_keys($localized));
            self::assertArrayNotHasKey('locales', $localized[$third]);
            self::assertSame(['ru', "АКЦИЯ {$marker}", null], [
                $localized[$third]['locale'],
                $localized[$third]['header'],
                $localized[$third]['text'],
            ]);

            $client->jsonRequest('POST', '/graphql', [
                'query' => 'query ($header: String) { newsSearch(locale: "ru", header: $header, client_type: 7002) { id locale header } }',
                'variables' => ['header' => $marker],
            ]);
            self::assertResponseIsSuccessful();
            self::assertSame(
                ['data' => ['newsSearch' => [['id' => $third, 'locale' => 'ru', 'header' => "АКЦИЯ {$marker}"]]]],
                $client->getInternalResponse()->toArray(),
            );

            $client->jsonRequest('POST', '/graphql', [
                'query' => 'query ($header: String) { newsSearch(header: $header, client_type: 7002, created_from: "2026-11-16", created_to: "2026-11-16") { id } }',
                'variables' => ['header' => $marker],
            ]);
            self::assertResponseIsSuccessful();
            self::assertSame(['data' => ['newsSearch' => [['id' => $third]]]], $client->getInternalResponse()->toArray());
        } finally {
            foreach ($ids as $id) {
                $client->request('DELETE', '/news/'.$id);
            }
        }
    }

    public function testNewsLifecycle(): void
    {
        self::skipWithoutTestDatabase();

        $client = self::createClient();
        $news = ['valid' => true, 'userid' => 17, 'start_at' => '2026-11-26 12:00:00'];
        $client->jsonRequest('POST', '/news', $news + [
            'image' => 'news.png',
            'updated_by' => 17,
            'locales' => ['uk' => ['header' => 'Новина', 'text' => 'Текст']],
        ]);

        self::assertResponseStatusCodeSame(201);
        $path = $client->getResponse()->headers->get('Location');
        $created = $client->getInternalResponse()->toArray()['data'];

        try {
            self::assertSame('news.png', $created['image']);
            $locales = array_column($created['locales'], null, 'locale');
            self::assertSame(['en', 'ru', 'uk'], array_keys($locales));
            self::assertNull($locales['en']['header']);

            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSame($created, $client->getInternalResponse()->toArray()['data']);

            $client->request('GET', $path.'/uk');
            self::assertResponseIsSuccessful();
            self::assertSame([$locales['uk']], $client->getInternalResponse()->toArray()['data']['locales']);

            $client->request('GET', $path.'/de');
            self::assertResponseStatusCodeSame(404);

            $client->jsonRequest('POST', '/graphql', [
                'query' => 'query ($id: Int!) { news(id: $id) { locales { locale } } newsLocalized(id: $id, locale: "uk") { locales { locale header text } } }',
                'variables' => ['id' => $created['id']],
            ]);
            self::assertResponseIsSuccessful();
            self::assertSame(['data' => [
                'news' => ['locales' => [['locale' => 'en'], ['locale' => 'ru'], ['locale' => 'uk']]],
                'newsLocalized' => ['locales' => [['locale' => 'uk', 'header' => 'Новина', 'text' => 'Текст']]],
            ]], $client->getInternalResponse()->toArray());

            $client->jsonRequest('PUT', $path, $news + [
                'image' => 'updated.png',
                'updated_by' => 42,
                'locales' => [
                    'en' => ['header' => null],
                    'uk' => ['header' => 'Оновлена новина'],
                ],
            ]);
            self::assertResponseIsSuccessful();
            $updated = $client->getInternalResponse()->toArray()['data'];
            self::assertSame('updated.png', $updated['image']);
            $updatedLocales = array_column($updated['locales'], null, 'locale');
            self::assertSame($locales['en'], $updatedLocales['en']);
            self::assertSame($locales['ru'], $updatedLocales['ru']);
            self::assertSame('Оновлена новина', $updatedLocales['uk']['header']);
            self::assertSame('Текст', $updatedLocales['uk']['text']);
            self::assertSame(42, $updatedLocales['uk']['updated_by']);
        } finally {
            $client->request('DELETE', $path);
            self::assertResponseStatusCodeSame(204);
        }

        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM news_content WHERE news_id = ?',
            [$created['id']],
        ));
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
        $client->request('DELETE', $path);
        self::assertResponseStatusCodeSame(404);
    }

    private static function skipWithoutTestDatabase(): void
    {
        if (!str_ends_with((string) parse_url($_SERVER['DATABASE_URL'] ?? '', PHP_URL_PATH), '_test')) {
            self::markTestSkipped('Set DATABASE_URL to a prepared database with a name ending in _test.');
        }
    }
}
