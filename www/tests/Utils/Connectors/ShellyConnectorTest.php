<?php

namespace App\Tests\Utils\Connectors;

use App\Controller\ChromecastController;
use App\Entity\Settings;
use App\Entity\ShellyDataStore;
use App\Repository\SettingsRepository;
use App\Utils\ConfigManager;
use App\Utils\Connectors\EcarConnector;
use App\Utils\Connectors\ShellyConnector;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ShellyConnectorTest extends TestCase
{
    /**
     * @dataProvider powerResponses
     */
    public function testToggleStatusUsesPower(array $responses, int $expectedStatus, $expectedPower): void
    {
        $device = ['ip' => '192.0.2.1', 'port' => 2, 'type' => 'toggle'];
        $connector = $this->connector($device, $responses, $this->createMock(EntityManagerInterface::class));

        $status = $connector->getStatus($device);

        self::assertSame($expectedStatus, $status['val']);
        self::assertEquals($expectedPower, $status['power']);
        self::assertArrayNotHasKey('online', $status);
    }

    public static function powerResponses(): array
    {
        return [
            'both ports consuming' => [[['meter/0', ['power' => 12.5]], ['meter/1', ['power' => 8]]], 1, 20.5],
            'only port 0 consuming' => [[['meter/0', ['power' => 12.5]], ['meter/1', ['power' => 0]]], 1, 12.5],
            'only port 1 consuming' => [[['meter/0', ['power' => 0]], ['meter/1', ['power' => 8]]], 1, 8],
            'zero power' => [[['meter/0', ['power' => 0]], ['meter/1', ['power' => 0]]], 0, 0],
            'nonpositive sum' => [[['meter/0', ['power' => 2]], ['meter/1', ['power' => -2]]], 0, 0],
            'newer device' => [[['meter/0', null], ['rpc/Switch.GetStatus?id=0', ['apower' => 8]], ['meter/1', null], ['rpc/Switch.GetStatus?id=1', ['apower' => 4]]], 1, 12],
        ];
    }

    public function testMissingPowerIsOffline(): void
    {
        $device = ['ip' => '192.0.2.1', 'port' => 2, 'type' => 'toggle'];
        $connector = $this->connector($device, [
            ['meter/0', ['power' => 10]],
            ['meter/1', null],
            ['rpc/Switch.GetStatus?id=1', ['output' => true]],
        ], $this->createMock(EntityManagerInterface::class));

        self::assertFalse($connector->getStatus($device)['online']);
    }

    /**
     * @dataProvider toggleCommands
     */
    public function testBothCommandsToggleAndStoreMeasuredStatus(int $command): void
    {
        $device = ['ip' => '192.0.2.1', 'port' => 2, 'type' => 'toggle'];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::callback(function ($entity) {
            return $entity instanceof ShellyDataStore && $entity->getData()['val'] === 1 && $entity->getData()['power'] == 42;
        }));
        $em->expects(self::once())->method('flush');
        $connector = $this->connector($device, [
            ['relay/2?turn=toggle', ['ison' => false]],
            ['meter/0', ['power' => 0]],
            ['meter/1', ['power' => 42]],
        ], $em);

        self::assertTrue($connector->rollerRelayAvailable());
        self::assertTrue($connector->executeCommand(0, $command));
    }

    public static function toggleCommands(): array
    {
        return [[0], [1]];
    }

    public function testFailedToggleDoesNotStoreStatus(): void
    {
        $device = ['ip' => '192.0.2.1', 'port' => 2, 'type' => 'toggle'];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $connector = $this->connector($device, [['relay/2?turn=toggle', null]], $em);

        self::assertFalse($connector->executeCommand(0, 1));
    }

    public function testMissingPowerAfterToggleIsNotStored(): void
    {
        $device = ['ip' => '192.0.2.1', 'port' => 2, 'type' => 'toggle'];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $connector = $this->connector($device, [
            ['relay/2?turn=toggle', ['ison' => true]],
            ['meter/0', null],
            ['rpc/Switch.GetStatus?id=0', null],
        ], $em);

        self::assertTrue($connector->executeCommand(0, 1));
    }

    public function testAutomaticSwitchingRequiresAvailablePower(): void
    {
        $device = ['ip' => '192.0.2.1', 'port' => 2, 'type' => 'toggle', 'nominalPower' => 100];
        $repository = $this->createMock(SettingsRepository::class);
        $repository->method('getMode')->willReturn(Settings::MODE_AUTO);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $connector = $this->connector($device, [
            ['meter/0', ['power' => 10]],
            ['meter/1', null],
            ['rpc/Switch.GetStatus?id=1', null],
        ], $em);

        self::assertFalse($connector->switchOK(0));
    }

    /**
     * @dataProvider relayCommands
     */
    public function testRelayCommandsRemainSetCommands(int $command, array $responses): void
    {
        $device = ['ip' => '192.0.2.1', 'port' => 2, 'type' => 'relay'];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');
        $connector = $this->connector($device, $responses, $em);

        self::assertTrue($connector->executeCommand(0, $command));
    }

    public static function relayCommands(): array
    {
        return [
            'off' => [0, [['relay/2?turn=off', ['ison' => false]], ['relay/2', ['ison' => false]]]],
            'on' => [1, [['relay/2?turn=on', ['ison' => true]], ['relay/2', ['ison' => true]], ['meter/2', ['power' => 42]]]],
        ];
    }

    private function connector(array $device, array $responses, EntityManagerInterface $em): ShellyConnector
    {
        $client = new MockHttpClient(function ($method, $url) use (&$responses) {
            self::assertNotEmpty($responses, 'Unexpected Shelly request');
            [$path, $body] = array_shift($responses);
            self::assertSame('GET', $method);
            self::assertSame('http://192.0.2.1/'.$path, $url);

            return new MockResponse(json_encode($body), ['http_code' => $body === null ? 404 : 200]);
        });

        return new ShellyConnector(
            $this->createMock(ChromecastController::class),
            $this->createMock(ConfigManager::class),
            $em,
            $this->createMock(EcarConnector::class),
            $client,
            ['shelly' => [$device]],
            'localhost',
            '/'
        );
    }
}
