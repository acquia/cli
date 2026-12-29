<?php

declare(strict_types=1);

namespace Acquia\Cli\Tests\Commands\Remote;

use Acquia\Cli\Command\CommandBase;
use Acquia\Cli\Command\Remote\DrushCommand;
use Acquia\Cli\Helpers\SshHelper;
use AcquiaCloudApi\Exception\ApiErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use Prophecy\Argument;

/**
 * @property DrushCommand $command
 */
class DrushCommandTest extends SshCommandTestBase
{
    protected function createCommand(): CommandBase
    {
        return $this->injectCommand(DrushCommand::class);
    }

    /**
     * @return array<array<array<string>>>
     */
    public static function providerTestRemoteDrushCommand(): array
    {
        return [
            [
                [
                    'drush_command' => 'status --fields=db-status',
                ],
            ],
            [
                [
                    'drush_command' => 'status --fields=db-status',
                ],
            ],
        ];
    }

    #[DataProvider('providerTestRemoteDrushCommand')]
    public function testRemoteDrushCommand(array $args): void
    {
        $this->mockGetEnvironment();
        [$process, $localMachineHelper] = $this->mockForExecuteCommand();
        $localMachineHelper->checkRequiredBinariesExist(['ssh'])
            ->shouldBeCalled();
        $sshCommand = [
            'ssh',
            'site.dev@sitedev.ssh.hosted.acquia-sites.com',
            '-t',
            '-o StrictHostKeyChecking=accept-new',
            '-o AddressFamily inet',
            '-o LogLevel=ERROR',
            'cd /var/www/html/site.dev/docroot; ',
            'drush',
            '--uri=http://sitedev.hosted.acquia-sites.com status --fields=db-status',
        ];
        $localMachineHelper
            ->execute($sshCommand, Argument::type('callable'), null, true, null, null)
            ->willReturn($process->reveal())
            ->shouldBeCalled();

        $this->command->sshHelper = new SshHelper($this->output, $localMachineHelper->reveal(), $this->logger);
        $this->executeCommand($args, self::inputChooseEnvironment());

        // Assert.
        $this->getDisplay();
    }

    public function testRemoteDrushCommandWithMeoV3EnvUuid(): void
    {
        $uuid = '3e8ecbec-ea7c-4260-8414-ef2938c859bc';
        // v2 /environments/{uuid} rejects codebase-scoped MEO UUIDs.
        $this->clientProphecy->request('get', "/environments/$uuid")
            ->willThrow(new ApiErrorException(
                (object) ['error' => 'not_found', 'message' => 'The ID is not a valid environment ID']
            ))
            ->shouldBeCalled();
        // v3 /v3/environments/{uuid} resolves the MEO environment.
        $this->clientProphecy->request('get', "/v3/environments/$uuid")
            ->willReturn(self::mockMeoV3EnvironmentResponse($uuid))
            ->shouldBeCalled();

        [$process, $localMachineHelper] = $this->mockForExecuteCommand();
        $localMachineHelper->checkRequiredBinariesExist(['ssh'])
            ->shouldBeCalled();
        $sshCommand = [
            'ssh',
            'site.dev@sitedev.ssh.hosted.acquia-sites.com',
            '-t',
            '-o StrictHostKeyChecking=accept-new',
            '-o AddressFamily inet',
            '-o LogLevel=ERROR',
            'cd /var/www/html/site.dev/docroot; ',
            'drush',
            'status --fields=db-status',
        ];
        $localMachineHelper
            ->execute($sshCommand, Argument::type('callable'), null, true, null, null)
            ->willReturn($process->reveal())
            ->shouldBeCalled();

        $this->command->sshHelper = new SshHelper($this->output, $localMachineHelper->reveal(), $this->logger);
        $this->executeCommand([
            'drush_command' => 'status --fields=db-status',
            'environmentId' => $uuid,
        ]);

        $this->getDisplay();
    }
}
