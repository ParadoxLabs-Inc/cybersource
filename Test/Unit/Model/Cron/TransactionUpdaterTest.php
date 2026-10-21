<?php

declare(strict_types=1);

namespace ParadoxLabs\CyberSource\Test\Unit\Model\Cron;

use Exception;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\RuntimeException;
use Magento\Sales\Api\Data\OrderInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use ParadoxLabs\CyberSource\Helper\Data;
use ParadoxLabs\CyberSource\Model\Config\Config;
use ParadoxLabs\CyberSource\Model\Cron\TransactionUpdater;
use ParadoxLabs\CyberSource\Model\Service\Rest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \ParadoxLabs\CyberSource\Model\Cron\TransactionUpdater
 */
class TransactionUpdaterTest extends TestCase
{
    private Rest|MockObject $rest;
    private Emulation|MockObject $emulator;
    private Data|MockObject $helper;
    private TransactionUpdater $updater;

    protected function setUp(): void
    {
        $this->rest     = $this->createMock(Rest::class);
        $this->emulator = $this->createMock(Emulation::class);
        $this->helper   = $this->createMock(Data::class);

        $config = $this->createMock(Config::class);
        $config->method('getMerchantId')->willReturnCallback(static fn($storeId): string => 'MID' . $storeId);
        $config->method('moduleIsActive')->willReturn(true);

        $stores = [];
        foreach ([1, 2] as $storeId) {
            $store = $this->createMock(Store::class);
            $store->method('getId')->willReturn($storeId);
            $store->method('getIsActive')->willReturn(true);
            $stores[] = $store;
        }

        $storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $storeRepository->method('getList')->willReturn($stores);

        $this->updater = new TransactionUpdater(
            $this->rest,
            $config,
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(OrderInterfaceFactory::class),
            $this->helper,
            $storeRepository,
            $this->emulator,
            $this->createMock(TransactionRepositoryInterface::class),
            $this->buildReviewOrderCollectionFactory()
        );
    }

    public function testEmulationIsStoppedForEveryStoreWhenTheReportRequestFails(): void
    {
        // A failing store must not leave its emulated environment active for the next store.
        $this->rest->method('get')->willThrowException(
            new RuntimeException(__('generic'), new Exception('Unauthorized', 401), 401)
        );

        $this->emulator->expects($this->exactly(2))->method('startEnvironmentEmulation');
        $this->emulator->expects($this->exactly(2))->method('stopEnvironmentEmulation');
        $this->helper->expects($this->exactly(2))->method('log');

        $this->updater->execute();
    }

    public function testEmptyReport404IsNotLogged(): void
    {
        $this->rest->method('get')->willThrowException(
            new RuntimeException(__('generic'), new Exception('Requested Resource Not Found', 404), 404)
        );

        $this->emulator->expects($this->exactly(2))->method('stopEnvironmentEmulation');
        $this->helper->expects($this->never())->method('log');

        $this->updater->execute();
    }

    /**
     * Build an order collection factory whose query reports one CyberSource order awaiting review.
     *
     * @return CollectionFactory&MockObject
     */
    private function buildReviewOrderCollectionFactory(): CollectionFactory
    {
        $select = $this->createMock(Select::class);
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->willReturnArgument(0);
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('setCurPage')->willReturnSelf();
        $collection->method('getFirstItem')->willReturn(new DataObject(['id' => 1]));

        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return $factory;
    }
}
