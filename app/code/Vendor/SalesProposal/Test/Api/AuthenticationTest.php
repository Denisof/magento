<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;

/**
 * Matrix 2 — every route of both planes is closed to an anonymous caller.
 *
 * The invariant: no route in webapi.xml is reachable without a token. This is the cheapest possible
 * mistake to make — a `<resources><resource ref="anonymous"/></resources>` block copied from a public
 * endpoint, or a route added later without one at all — and the most expensive to discover in
 * production, because a proposal holds negotiated prices and purchase-order references.
 *
 * The test enumerates the routes rather than sampling them, and it will not enumerate a route that does
 * not exist: a typo in a URL below answers 404, not 401, and fails.
 *
 * The status is **401, not 403**, and that is core's answer, not a choice this module made:
 * Magento\Webapi\Controller\Rest\RequestValidator::checkPermissions() throws an AuthorizationException
 * that the framework maps to HTTP_UNAUTHORIZED. A test that expected 403 here would be asserting a
 * belief about Magento rather than Magento's behaviour.
 *
 * The ids in the paths are arbitrary: authorization is decided before the service is ever called, so an
 * anonymous caller must not be able to tell an existing proposal from an imaginary one either.
 *
 * @magentoAppIsolation enabled
 */
class AuthenticationTest extends ProposalApiTestCase
{
    /**
     * Every declared route, with no Authorization header at all.
     *
     * @dataProvider routeProvider
     */
    public function testEveryRouteRefusesAnAnonymousCaller(string $method, string $path): void
    {
        $response = $this->request($method, $path, $method === 'POST' ? [] : null, null);

        self::assertSame(
            401,
            $response['status'],
            "{$method} {$path} answered {$response['status']} to a caller with no token."
        );
    }

    /**
     * The complete surface declared in SalesProposalApi/etc/webapi.xml — customer plane first.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function routeProvider(): array
    {
        return [
            'customer plane: list mine' => ['GET', '/V1/sales-proposals/mine'],
            'customer plane: get mine' => ['GET', '/V1/sales-proposals/mine/1'],
            'sales plane: create' => ['POST', '/V1/sales-proposals'],
            'sales plane: list' => ['GET', '/V1/sales-proposals?searchCriteria[current_page]=1'],
            'sales plane: get' => ['GET', '/V1/sales-proposals/1'],
            'sales plane: revoke' => ['DELETE', '/V1/sales-proposals/1'],
            'sales plane: open' => ['POST', '/V1/sales-proposals/1/open'],
            'sales plane: add items' => ['POST', '/V1/sales-proposals/1/items'],
            'sales plane: remove item' => ['DELETE', '/V1/sales-proposals/1/items/1'],
            'sales plane: list for customer' => [
                'GET',
                '/V1/customers/1/sales-proposals?searchCriteria[current_page]=1',
            ],
        ];
    }
}
