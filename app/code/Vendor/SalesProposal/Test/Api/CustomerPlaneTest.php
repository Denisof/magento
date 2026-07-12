<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Api;

use Vendor\SalesProposal\Test\Api\Support\ProposalApiTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Matrix 4, 5 and 6 — the customer plane answers for the caller, and for nobody else.
 *
 * `self` proves *authentication*, not *ownership*: it says "some customer is logged in", never "this
 * proposal is yours". Three separate ways of asking the same forbidden question are closed here, and
 * each needs HTTP to be closed convincingly, because two of the three defences (the route-level
 * `force="true"` customer id, and the ACL) exist only in webapi.xml.
 *
 * @magentoAppIsolation enabled
 */
class CustomerPlaneTest extends ProposalApiTestCase
{
    /**
     * Matrix 4 — the existence oracle is closed: a foreign proposal and an imaginary one are the same 404.
     *
     * This is the sharpest test in the bolt. A 403 on someone else's proposal ("it exists, but not for
     * you") lets any customer with an account walk the id space and learn exactly how many negotiated
     * offers the business is carrying and which ids are real. So the two answers must be
     * indistinguishable: same status, same message, same parameter shape — and the only thing that
     * differs is the id the *caller themselves* supplied, which tells them nothing they did not already
     * know.
     *
     * The stack trace is excluded from the comparison, and deliberately: Magento attaches one to every
     * error in developer mode (production mode withholds it), and it names the class that threw —
     * OwnershipValidator for the foreign proposal, ProposalRepository for the missing one. That is core's
     * debugging affordance, not this module's contract, and the framework's own helper
     * (WebapiAbstract::processRestExceptionResult) strips it for exactly this kind of comparison. What a
     * client is given — message and parameters — is identical.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testAForeignProposalAndANonexistentOneAnswerIdentically(): void
    {
        $ownerId = $this->customerIdOf(self::OWNER_EMAIL);
        $foreignId = (int)$this->createDraft($this->fullSalesToken(), ['customer_id' => $ownerId])['entity_id'];
        $imaginaryId = $foreignId + 999_000;

        $intruder = $this->customerToken(self::OTHER_EMAIL);

        $foreign = $this->request('GET', "/V1/sales-proposals/mine/{$foreignId}", null, $intruder);
        $imaginary = $this->request('GET', "/V1/sales-proposals/mine/{$imaginaryId}", null, $intruder);

        self::assertSame(404, $foreign['status'], 'Someone else\'s proposal does not exist, as far as you know.');
        self::assertSame(404, $imaginary['status']);

        $foreignBody = $this->withoutTrace($foreign['body']);
        $imaginaryBody = $this->withoutTrace($imaginary['body']);

        self::assertSame(
            ['message', 'parameters'],
            array_keys($foreignBody),
            'The 404 body carries a message and its parameters, and nothing else that could differ.'
        );
        self::assertSame(
            $foreignBody['message'],
            $imaginaryBody['message'],
            'The two messages must be byte-for-byte identical.'
        );
        self::assertSame(
            array_keys($foreignBody['parameters']),
            array_keys($imaginaryBody['parameters']),
            'The two parameter shapes must be identical.'
        );

        // The one and only difference: the id the caller themselves put in the URL.
        self::assertSame([$foreignId], $foreignBody['parameters']);
        self::assertSame([$imaginaryId], $imaginaryBody['parameters']);
        self::assertSame(
            $imaginaryBody,
            $this->withIdReplaced($foreignBody, $foreignId, $imaginaryId),
            'Substituting the requested id turns one answer into the other, exactly.'
        );

        // And the owner can still read it — the 404 is about the caller, not about the proposal.
        self::assertSame(
            200,
            $this->request(
                'GET',
                "/V1/sales-proposals/mine/{$foreignId}",
                null,
                $this->customerToken(self::OWNER_EMAIL)
            )['status'],
            'The proposal the intruder could not find is perfectly real to its owner.'
        );
    }

    /**
     * Matrix 5 — /mine is scoped to the token's customer, and the scope comes from the token.
     *
     * The route forces customerId from the access token
     * (`<parameter name="customerId" force="true">%customer_id%</parameter>`), so a client cannot even
     * name another customer. Two customers are seeded precisely so that "returns only theirs" is a claim
     * with something to be wrong about.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testMineListsOnlyTheCallersProposals(): void
    {
        $salesToken = $this->fullSalesToken();
        $ownerId = $this->customerIdOf(self::OWNER_EMAIL);
        $otherId = $this->customerIdOf(self::OTHER_EMAIL);

        $mineA = (int)$this->createDraft($salesToken, ['customer_id' => $ownerId, 'name' => 'Mine A'])['entity_id'];
        $mineB = (int)$this->createDraft($salesToken, ['customer_id' => $ownerId, 'name' => 'Mine B'])['entity_id'];
        $theirs = (int)$this->createDraft($salesToken, ['customer_id' => $otherId, 'name' => 'Theirs'])['entity_id'];

        $listed = $this->request(
            'GET',
            '/V1/sales-proposals/mine?searchCriteria[current_page]=1',
            null,
            $this->customerToken(self::OWNER_EMAIL)
        );

        self::assertSame(200, $listed['status']);

        $ids = $this->idsOf($listed['body']);
        sort($ids);
        self::assertSame([$mineA, $mineB], $ids, 'The caller sees their two proposals.');
        self::assertNotContains($theirs, $ids, 'And not the other customer\'s.');
        self::assertSame(2, (int)$listed['body']['total_count'], 'The count is scoped too, not just the page.');
    }

    /**
     * Matrix 6 — a hostile searchCriteria naming another customer is neutralized, not obeyed.
     *
     * GET /mine takes an arbitrary SearchCriteria, so a client can send
     * `filter_groups[0][filters][0][field]=customer_id&...[value]=<someone else>`. Magento ORs the
     * filters *within* a group and ANDs *between* groups, so merely appending an owner filter to the
     * caller's criteria could land it beside a foreign customer_id in a group the caller controls — and
     * an OR there is the leak this plane exists to prevent.
     *
     * ProposalQuery strips every customer_id filter and forces its own back as a group of its own. The
     * hostile criteria is therefore answered, not rejected: the caller gets their own proposals, which is
     * the answer they were always entitled to.
     *
     * @magentoApiDataFixture Vendor_SalesProposal::Test/Api/_files/proposal_customers.php
     */
    public function testHostileSearchCriteriaCannotNameAnotherCustomer(): void
    {
        $salesToken = $this->fullSalesToken();
        $ownerId = $this->customerIdOf(self::OWNER_EMAIL);
        $otherId = $this->customerIdOf(self::OTHER_EMAIL);

        $mine = (int)$this->createDraft($salesToken, ['customer_id' => $ownerId])['entity_id'];
        $theirs = (int)$this->createDraft($salesToken, ['customer_id' => $otherId])['entity_id'];

        $attacker = $this->customerToken(self::OWNER_EMAIL);

        // 1. Ask for the other customer's proposals outright.
        $named = $this->request(
            'GET',
            '/V1/sales-proposals/mine?' . $this->filterQuery(ProposalInterface::CUSTOMER_ID, $otherId),
            null,
            $attacker
        );

        self::assertSame(200, $named['status'], 'The hostile criteria is neutralized, not rejected.');
        self::assertSame([$mine], $this->idsOf($named['body']), 'Naming another customer_id yields your own.');

        // 2. Ask for "mine OR theirs" in one group, which is what an OR would have to honour.
        $ored = $this->request(
            'GET',
            '/V1/sales-proposals/mine?' . http_build_query([
                'searchCriteria' => [
                    'filter_groups' => [
                        [
                            'filters' => [
                                ['field' => 'customer_id', 'value' => (string)$ownerId, 'condition_type' => 'eq'],
                                ['field' => 'customer_id', 'value' => (string)$otherId, 'condition_type' => 'eq'],
                            ],
                        ],
                    ],
                ],
            ]),
            null,
            $attacker
        );

        self::assertSame(200, $ored['status']);
        self::assertSame([$mine], $this->idsOf($ored['body']), 'An OR inside one group cannot widen the scope.');

        // 3. Ask for everything: customer_id >= 0. A range condition is not an equality, and a strip that
        //    only looked at 'eq' filters would let this one through.
        $ranged = $this->request(
            'GET',
            '/V1/sales-proposals/mine?' . $this->filterQuery(ProposalInterface::CUSTOMER_ID, 0, 'gteq'),
            null,
            $attacker
        );

        self::assertSame(200, $ranged['status']);
        self::assertSame([$mine], $this->idsOf($ranged['body']), 'The strip is by field, not by condition type.');
        self::assertNotContains($theirs, $this->idsOf($ranged['body']));
    }

    /**
     * Rewrite every occurrence of one id with another, so two error bodies can be compared for
     * everything *except* the id their caller chose.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function withIdReplaced(array $body, int $from, int $to): array
    {
        $body['parameters'] = array_map(
            static fn (mixed $parameter): mixed => $parameter === $from ? $to : $parameter,
            $body['parameters']
        );

        return $body;
    }
}
