<?php

declare(strict_types=1);

namespace Acquia\Cli\Tests\Commands\Remote;

use Acquia\Cli\Helpers\LocalMachineHelper;
use Acquia\Cli\Tests\CommandTestBase;
use Symfony\Component\Process\Process;

abstract class SshCommandTestBase extends CommandTestBase
{
    /**
     * @return array<mixed>
     */
    protected function mockForExecuteCommand(): array
    {
        $process = $this->prophet->prophesize(Process::class);
        $process->isSuccessful()->willReturn(true);
        $process->getExitCode()->willReturn(0);
        $localMachineHelper = $this->prophet->prophesize(LocalMachineHelper::class);
        $localMachineHelper->useTty()->willReturn(false)->shouldBeCalled();
        return [$process, $localMachineHelper];
    }

    protected static function mockMeoV3EnvironmentResponse(string $uuid): object
    {
        return (object) [
            'code_switch_status' => 'IDLE',
            'description' => '',
            'flags' => (object) ['production' => false],
            'id' => $uuid,
            'label' => 'MEO Env',
            'name' => 'env_' . $uuid,
            'properties' => (object) [],
            'reference' => 'master',
            'ssh_url' => 'site.dev@sitedev.ssh.hosted.acquia-sites.com',
            'status' => 'normal',
            '_links' => (object) [],
        ];
    }
}
