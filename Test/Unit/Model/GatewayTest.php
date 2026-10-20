<?php

declare(strict_types=1);

namespace ParadoxLabs\CyberSource\Test\Unit\Model;

use Exception;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\RuntimeException;
use Magento\Framework\HTTP\ClientInterfaceFactory;
use Magento\Payment\Gateway\Command\CommandException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use ParadoxLabs\CyberSource\Model\Card;
use ParadoxLabs\CyberSource\Model\Config\Config;
use ParadoxLabs\CyberSource\Model\Gateway;
use ParadoxLabs\CyberSource\Model\Gateway\Context;
use ParadoxLabs\CyberSource\Model\Service\Rest;
use ParadoxLabs\CyberSource\Model\Service\UnifiedCheckout\FollowOn;
use ParadoxLabs\CyberSource\Model\Service\UnifiedCheckout\Response as UnifiedCheckoutResponse;
use ParadoxLabs\TokenBase\Helper\Data;
use ParadoxLabs\TokenBase\Model\Gateway\Response as GatewayResponse;
use ParadoxLabs\TokenBase\Model\Gateway\ResponseFactory;
use ParadoxLabs\TokenBase\Model\Gateway\Xml;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \ParadoxLabs\CyberSource\Model\Gateway
 */
class GatewayTest extends TestCase
{
    private Gateway $gateway;
    private UnifiedCheckoutResponse|MockObject $ucResponse;
    private FollowOn|MockObject $followOn;
    private ResponseFactory|MockObject $responseFactory;
    private Rest|MockObject $rest;

    protected function setUp(): void
    {
        $this->ucResponse = $this->createMock(UnifiedCheckoutResponse::class);
        $this->followOn   = $this->createMock(FollowOn::class);
        $this->rest       = $this->createMock(Rest::class);

        $context = new Context(
            $this->createMock(Config::class),
            $this->rest,
            $this->ucResponse,
            $this->followOn,
        );

        $this->responseFactory = $this->createMock(ResponseFactory::class);
        $this->responseFactory->method('create')->willReturnCallback(
            static fn(array $args = []) => (new GatewayResponse())->setData($args['data'] ?? [])
        );

        $this->gateway = new Gateway(
            $this->createMock(Data::class),
            $this->createMock(Xml::class),
            $this->responseFactory,
            $this->createMock(ClientInterfaceFactory::class),
            $context,
        );
    }

    private function buildPayment(?string $transientToken = null): Payment&MockObject
    {
        $order = $this->createMock(Order::class);
        $order->method('getTotalDue')->willReturn(24.0);
        $order->method('getTotalPaid')->willReturn(24.0);

        $payment = $this->createMock(Payment::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAdditionalInformation')
            ->willReturnCallback(
                static fn(?string $key = null) => $key === 'transient_token' ? $transientToken : null
            );

        return $payment;
    }

    public function testAuthorizeDelegatesTransientPathToA1(): void
    {
        $payment  = $this->buildPayment('the.jwt.token');
        $expected = (new GatewayResponse())->setData(['transaction_id' => 'TXN1']);

        $this->ucResponse->expects($this->once())
            ->method('place')
            ->with($payment, 24.0)
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->authorize($payment, 24.0));
    }

    public function testAuthorizePassesLineItemsThrough(): void
    {
        // Issue #14: the items TokenBase attached (send_line_items gate) must reach the request
        // builder; a gateway with none set passes an empty list.
        $payment  = $this->buildPayment('the.jwt.token');
        $items    = [new DataObject(['sku' => 'WID-1'])];
        $expected = (new GatewayResponse())->setData(['transaction_id' => 'TXN1']);

        $this->gateway->setLineItems($items);

        $this->ucResponse->expects($this->once())
            ->method('place')
            ->with($payment, 24.0, false, $items)
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->authorize($payment, 24.0));
    }

    public function testAuthorizeStoredCardSeamThrowsUntilA4(): void
    {
        // No transient token -> stored-card path -> A4 seam, which fails loudly (not faked).
        $this->expectException(RuntimeException::class);

        $this->gateway->authorize($this->buildPayment(), 24.0);
    }

    public function testCaptureLinkedDelegatesToFollowOnWithStoredId(): void
    {
        $payment  = $this->buildPayment();
        $expected = (new GatewayResponse())->setData(['transaction_id' => 'CAP1']);

        $this->gateway->setHaveAuthorized(true)->setTransactionId('AUTHID9');

        $this->followOn->expects($this->once())
            ->method('capture')
            ->with($payment, 24.0, 'AUTHID9')
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->capture($payment, 24.0));
    }

    public function testCaptureLinkedPassesLineItemsThrough(): void
    {
        // Issue #14: invoice items attached by TokenBase ride the linked capture for L2/L3 data.
        $payment  = $this->buildPayment();
        $items    = [new DataObject(['sku' => 'WID-1'])];
        $expected = (new GatewayResponse())->setData(['transaction_id' => 'CAP1']);

        $this->gateway->setHaveAuthorized(true)->setTransactionId('AUTHID9')->setLineItems($items);

        $this->followOn->expects($this->once())
            ->method('capture')
            ->with($payment, 24.0, 'AUTHID9', $items)
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->capture($payment, 24.0));
    }

    public function testCaptureBundledDelegatesToA1WhenNoPriorAuth(): void
    {
        $payment  = $this->buildPayment('the.jwt.token');
        $expected = (new GatewayResponse())->setData(['transaction_id' => 'SALE1']);

        $this->gateway->setHaveAuthorized(false);

        $this->ucResponse->expects($this->once())
            ->method('place')
            ->with($payment, 24.0)
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->capture($payment, 24.0));
    }

    public function testCaptureRecaptureFiresOnSoapCode242(): void
    {
        $payment = $this->buildPayment('the.jwt.token');
        $card    = $this->createMock(Card::class);
        $this->gateway->setData('card', $card);

        $this->gateway->setHaveAuthorized(true)->setTransactionId('AUTHID9');

        // Linked capture throws the SOAP-equivalent not-followable code -> gateway must recapture bundled.
        $this->followOn->expects($this->once())
            ->method('capture')
            ->willThrowException(new CommandException(__('gone'), null, 242));

        $expected = (new GatewayResponse())->setData(['transaction_id' => 'SALE_RETRY']);
        $this->ucResponse->expects($this->once())
            ->method('place')
            ->with($payment, 24.0)
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->capture($payment, 24.0));
    }

    public function testRefundLinkedDelegatesToFollowOn(): void
    {
        $payment  = $this->buildPayment();
        $expected = (new GatewayResponse())->setData(['transaction_id' => 'REF1']);

        $this->gateway->setTransactionId('CAPID7');

        $this->followOn->expects($this->once())
            ->method('refund')
            ->with($payment, 5.25, 'CAPID7')
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->refund($payment, 5.25));
    }

    public function testRefundUnlinkedFallbackFiresOnSoapCode241(): void
    {
        $payment = $this->buildPayment();
        // Parent txn is the CAPTURE id (PAYID3-capture); the unlinked credit must target the original
        // PAYMENT id (PAYID3, suffix stripped), NOT the capture id the linked refund failed against.
        $payment->method('getParentTransactionId')->willReturn('PAYID3-capture');
        $card    = $this->createMock(Card::class);
        $this->gateway->setData('card', $card);
        $this->gateway->setTransactionId('CAPID7');

        $this->followOn->expects($this->once())
            ->method('refund')
            ->willThrowException(new CommandException(__('expired'), null, 241));

        $expected = (new GatewayResponse())->setData(['transaction_id' => 'CREDIT1']);
        $this->followOn->expects($this->once())
            ->method('refundUnlinked')
            ->with($payment, 5.0, 'PAYID3')
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->refund($payment, 5.0));
    }

    public function testVoidDelegatesReversalToFollowOn(): void
    {
        // Uncaptured auth (totalDue > 0) -> auth reversal on the auth id.
        $payment  = $this->buildPayment();
        $expected = (new GatewayResponse())->setData(['transaction_id' => 'REV1']);

        $this->gateway->setTransactionId('AUTHID9');

        $this->followOn->expects($this->once())
            ->method('void')
            ->with($payment, 24.0, 'AUTHID9')
            ->willReturn($expected);
        $this->followOn->expects($this->never())->method('voidCapture');

        $this->assertSame($expected, $this->gateway->void($payment));
    }

    public function testVoidSettledCaptureRoutesToCaptureVoid(): void
    {
        // Settled order (totalDue == 0) -> capture void on the capture id, NOT an auth reversal.
        $order = $this->createMock(Order::class);
        $order->method('getTotalDue')->willReturn(0.0);
        $order->method('getTotalPaid')->willReturn(24.0);

        $payment = $this->createMock(Payment::class);
        $payment->method('getOrder')->willReturn($order);

        $expected = (new GatewayResponse())->setData(['transaction_id' => 'VC1']);

        $this->gateway->setTransactionId('CAPID7');

        $this->followOn->expects($this->never())->method('void');
        $this->followOn->expects($this->once())
            ->method('voidCapture')
            ->with($payment, 'CAPID7')
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->void($payment));
    }

    public function testDeleteCardIssuesTmsDeleteOnStoredPaymentId(): void
    {
        // profileId stays stubbed to prove deleteCard never reads it (standalone TMS payment instrument).
        $card = $this->createMock(Card::class);
        $card->method('getPaymentId')->willReturn('PI_123');
        $card->method('getProfileId')->willReturn('CUST_456');
        $this->gateway->setCard($card);

        $expected = (new GatewayResponse())->setData(['is_approved' => true]);
        $this->followOn->expects($this->once())
            ->method('deleteCard')
            ->with('PI_123')
            ->willReturn($expected);

        $this->assertSame($expected, $this->gateway->deleteCard());
    }

    public function testDeleteCardWithEmptyPaymentIdSkipsRemoteDeleteAndApproves(): void
    {
        // Untokenized card (uc_token_missing) has no paymentId: an empty-id DELETE would 404 and block the
        // local card delete. The gateway must skip the remote delete entirely and approve so the card is
        // removed locally.
        $card = $this->createMock(Card::class);
        $card->method('getPaymentId')->willReturn('');
        $card->method('getProfileId')->willReturn('CUST_456');
        $this->gateway->setCard($card);

        $this->followOn->expects($this->never())->method('deleteCard');

        $response = $this->gateway->deleteCard();

        $this->assertTrue((bool)$response->getData('is_approved'));
    }

    public function testFraudUpdateTreatsEmptyReport404AsNoUpdate(): void
    {
        // Rest raises a generic-message RuntimeException with the HTTP status as the code. A 404 on the
        // conversion report means no decisions in the window: no update, not an error.
        $this->rest->method('get')->willThrowException(
            new RuntimeException(__('generic'), new Exception('Requested Resource Not Found', 404), 404)
        );

        $response = $this->gateway->fraudUpdate($this->buildPayment(), 'TXN1');

        $this->assertFalse($response->getData('is_approved'));
        $this->assertFalse($response->getData('is_denied'));
    }

    public function testFraudUpdateRethrowsNon404ReportErrors(): void
    {
        $this->rest->method('get')->willThrowException(
            new RuntimeException(__('generic'), new Exception('Unauthorised access', 401), 401)
        );

        $this->expectException(RuntimeException::class);

        $this->gateway->fraudUpdate($this->buildPayment(), 'TXN1');
    }

    public function testFraudUpdateApprovesOnMatchingAcceptDecision(): void
    {
        $this->rest->method('get')->willReturn((string)json_encode([
            'conversionDetails' => [
                [
                    'requestId' => 'OTHER',
                    'originalDecision' => 'REVIEW',
                    'newDecision' => 'REJECT',
                ],
                [
                    'requestId' => 'TXN1',
                    'originalDecision' => 'REVIEW',
                    'newDecision' => 'ACCEPT',
                ],
            ],
        ]));

        $response = $this->gateway->fraudUpdate($this->buildPayment(), 'TXN1');

        $this->assertTrue($response->getData('is_approved'));
        $this->assertFalse($response->getData('is_denied'));
    }

    public function testAcceptPaymentWithCapturePostsCaseActionAndReportsCapture(): void
    {
        $payment = $this->buildPayment();
        $payment->method('getLastTransId')->willReturn('TXN1');

        $this->rest->expects($this->once())
            ->method('post')
            ->with(
                '/risk/v1/decisions/TXN1/actions',
                [
                    'decisionInformation' => [
                        'decision' => 'ACCEPT',
                        'comments' => 'Accepted in Magento admin.',
                    ],
                    'processingInformation' => [
                        'actionList' => [
                            'CAPTURE',
                        ],
                    ],
                ],
                'application/json'
            )
            ->willReturn([
                'status' => 'ACCEPTED',
                '_embedded' => [
                    'capture' => [
                        'status' => 'PENDING',
                        '_links' => [
                            'self' => [
                                'href' => '/pts/v2/captures/CAP1',
                            ],
                        ],
                    ],
                ],
            ]);

        $response = $this->gateway->acceptPayment($payment, true);

        $this->assertTrue($response->getData('is_approved'));
        $this->assertFalse($response->getData('is_denied'));
        $this->assertSame('PENDING', $response->getData('capture_status'));
        $this->assertSame('/pts/v2/captures/CAP1', $response->getData('capture_href'));
    }

    public function testAcceptPaymentWithoutCaptureSendsNoActionList(): void
    {
        $payment = $this->buildPayment();
        $payment->method('getLastTransId')->willReturn('TXN1');

        $this->rest->expects($this->once())
            ->method('post')
            ->with(
                '/risk/v1/decisions/TXN1/actions',
                $this->callback(static fn(array $params): bool => !isset($params['processingInformation']))
            )
            ->willReturn(['status' => 'ACCEPTED']);

        $this->assertTrue($this->gateway->acceptPayment($payment)->getData('is_approved'));
    }

    public function testDenyPaymentRejectsCaseAndReversesAuth(): void
    {
        $payment = $this->buildPayment();
        $payment->method('getLastTransId')->willReturn('TXN1');

        $this->rest->expects($this->once())
            ->method('post')
            ->with(
                '/risk/v1/decisions/TXN1/actions',
                $this->callback(
                    static fn(array $params): bool => $params['decisionInformation']['decision'] === 'REJECT'
                        && $params['processingInformation']['actionList'] === ['REVERSE']
                )
            )
            ->willReturn([
                'status' => 'ACCEPTED',
                '_embedded' => [
                    'reversal' => [
                        'status' => 'REVERSED',
                    ],
                ],
            ]);

        $response = $this->gateway->denyPayment($payment);

        $this->assertTrue($response->getData('is_denied'));
        $this->assertFalse($response->getData('is_approved'));
        $this->assertSame('REVERSED', $response->getData('reversal_status'));
    }

    public function testCaseActionSurfacesGatewayReasonToAdmin(): void
    {
        $this->rest->method('post')->willThrowException(
            new RuntimeException(__('generic'), new Exception('Case is already closed', 422), 422)
        );

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('CyberSource could not apply the ACCEPT decision: Case is already closed');

        $this->gateway->acceptPayment($this->buildPayment());
    }

    public function testCaseActionFailsWhenStatusIsNotAccepted(): void
    {
        $this->rest->method('post')->willReturn(['status' => 'REJECTED']);

        $this->expectException(LocalizedException::class);

        $this->gateway->denyPayment($this->buildPayment());
    }

    public function testAcceptPaymentFailsWhenRequestedCaptureIsNotConfirmed(): void
    {
        // The case is accepted but no capture came back: Magento must not mark the invoice paid.
        $this->rest->method('post')->willReturn(['status' => 'ACCEPTED']);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('did not confirm the capture');

        $this->gateway->acceptPayment($this->buildPayment(), true);
    }
}
