<?php

declare(strict_types=1);

namespace App\Tests\Functional\Platform;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The OpenAPI description is registered in dev only (ADR-0040).
 *
 * The test environment loads the same route files as production apart from the when@dev
 * block, so a 404 here is the closest a unit of this suite gets to "production does not serve
 * it". The production image itself is probed by the deploy-smoke workflow.
 */
final class ApiDescriptionIsNotServedTest extends WebTestCase
{
    public function testTheOpenApiDescriptionIsNotServedOutsideDev(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/doc.json');

        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('"openapi"', (string) $client->getResponse()->getContent());
    }
}
