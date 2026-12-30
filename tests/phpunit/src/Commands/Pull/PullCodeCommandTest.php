<?php

declare(strict_types=1);

namespace Acquia\Cli\Tests\Commands\Pull;

use Acquia\Cli\Command\CommandBase;
use Acquia\Cli\Command\Ide\IdePhpVersionCommand;
use Acquia\Cli\Command\Pull\PullCodeCommand;
use Acquia\Cli\Tests\Commands\Ide\IdeHelper;
use AcquiaCloudApi\Exception\ApiErrorException;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

/**
 * @property \Acquia\Cli\Command\Pull\PullCodeCommand $command
 */
class PullCodeCommandTest extends PullCommandTestBase
{
    protected function createCommand(): CommandBase
    {
        $this->httpClientProphecy = $this->prophet->prophesize(Client::class);

        return new PullCodeCommand(
            $this->localMachineHelper,
            $this->datastoreCloud,
            $this->datastoreAcli,
            $this->cloudCredentials,
            $this->telemetryHelper,
            $this->acliRepoRoot,
            $this->clientServiceProphecy->reveal(),
            $this->sshHelper,
            $this->sshDir,
            $this->logger,
            $this->selfUpdateManager,
            $this->httpClientProphecy->reveal()
        );
    }

    public function testCloneRepo(): void
    {
        // Unset repo root. Mimics failing to find local git repo. Command must be re-created
        // to re-inject the parameter into the command.
        $this->acliRepoRoot = '';
        $this->command = $this->createCommand();
        // Client responses.
        $environment = $this->mockGetEnvironment();
        $localMachineHelper = $this->mockReadIdePhpVersion();
        $process = $this->mockProcess();
        $dir = Path::join($this->vfsRoot->url(), 'empty-dir');
        mkdir($dir);
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $this->mockExecuteGitClone($localMachineHelper, $environment, $process, $dir);
        $this->mockExecuteGitCheckout($localMachineHelper, $environment->vcs->path, $dir, $process);
        $localMachineHelper->getFinder()->willReturn(new Finder());

        $inputs = [
            // Would you like to clone a project into the current directory?
            'y',
            // Select a Cloud Platform application:
            self::$INPUT_DEFAULT_CHOICE,
            // Would you like to link the project at ... ?
            'n',
            // Choose an Acquia environment:
            self::$INPUT_DEFAULT_CHOICE,
        ];
        $this->executeCommand([
            '--dir' => $dir,
            '--no-scripts' => true,
        ], $inputs);
    }

    public function testCloneRepoQuietForwardsNoOutput(): void
    {
        // At normal verbosity the git clone must run with output forwarding
        // disabled (printOutput=false). This pins the `>` verbosity comparison
        // so it cannot be loosened to `>=`.
        $this->acliRepoRoot = '';
        $this->command = $this->createCommand();
        $environment = $this->mockGetEnvironment();
        $localMachineHelper = $this->mockReadIdePhpVersion();
        $process = $this->mockProcess();
        $dir = Path::join($this->vfsRoot->url(), 'empty-dir-quiet');
        mkdir($dir);
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $this->mockExecuteGitClone($localMachineHelper, $environment, $process, $dir, false);
        $this->mockExecuteGitCheckout($localMachineHelper, $environment->vcs->path, $dir, $process);
        $localMachineHelper->getFinder()->willReturn(new Finder());

        $inputs = [
            'y',
            self::$INPUT_DEFAULT_CHOICE,
            'n',
            self::$INPUT_DEFAULT_CHOICE,
        ];
        $this->executeCommand([
            '--dir' => $dir,
            '--no-scripts' => true,
        ], $inputs, OutputInterface::VERBOSITY_NORMAL);
    }

    public function testPullCode(): void
    {
        $environment = $this->mockGetEnvironment();
        $this->createMockGitConfigFile();

        $localMachineHelper = $this->mockReadIdePhpVersion();
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $finder = $this->mockFinder();
        $localMachineHelper->getFinder()->willReturn($finder->reveal());

        $process = $this->mockProcess();
        $this->mockExecuteGitFetchAndCheckout($localMachineHelper, $process, $this->projectDir, $environment->vcs->path);
        $this->mockExecuteGitStatus(false, $localMachineHelper, $this->projectDir);

        $this->executeCommand([
            '--no-scripts' => true,
        ], self::inputChooseEnvironment());

        $output = $this->getDisplay();

        $this->assertStringContainsString('Select a Cloud Platform application:', $output);
        $this->assertStringContainsString('[0] Sample application 1', $output);
        $this->assertStringContainsString('Choose a Cloud Platform environment', $output);
        $this->assertStringContainsString('[0] Dev, dev (vcs: master)', $output);
    }

    public function testWithScripts(): void
    {
        touch(Path::join($this->projectDir, 'composer.json'));
        $environment = $this->mockGetEnvironment();
        $this->createMockGitConfigFile();

        $localMachineHelper = $this->mockReadIdePhpVersion();
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $finder = $this->mockFinder();
        $localMachineHelper->getFinder()->willReturn($finder->reveal());

        $process = $this->mockProcess();
        $this->mockExecuteGitFetchAndCheckout($localMachineHelper, $process, $this->projectDir, $environment->vcs->path);
        $this->mockExecuteGitStatus(false, $localMachineHelper, $this->projectDir);
        $process = $this->mockProcess();
        $this->mockExecuteComposerExists($localMachineHelper);
        $this->mockExecuteComposerInstall($localMachineHelper, $process);
        $this->mockExecuteDrushExists($localMachineHelper);
        $this->mockExecuteDrushStatus($localMachineHelper, $this->projectDir);
        $this->mockExecuteDrushCacheRebuild($localMachineHelper, $process);

        $this->executeCommand([], self::inputChooseEnvironment());

        $output = $this->getDisplay();

        $this->assertStringContainsString('Select a Cloud Platform application:', $output);
        $this->assertStringContainsString('[0] Sample application 1', $output);
        $this->assertStringContainsString('Choose a Cloud Platform environment', $output);
        $this->assertStringContainsString('[0] Dev, dev (vcs: master)', $output);
    }

    public function testNoComposerJson(): void
    {
        $environment = $this->mockGetEnvironment();
        $this->createMockGitConfigFile();

        $localMachineHelper = $this->mockReadIdePhpVersion();
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $finder = $this->mockFinder();
        $localMachineHelper->getFinder()->willReturn($finder->reveal());

        $process = $this->mockProcess();
        $this->mockExecuteGitFetchAndCheckout($localMachineHelper, $process, $this->projectDir, $environment->vcs->path);
        $this->mockExecuteGitStatus(false, $localMachineHelper, $this->projectDir);
        $process = $this->mockProcess();
        $this->mockExecuteDrushExists($localMachineHelper);
        $this->mockExecuteDrushStatus($localMachineHelper, $this->projectDir);
        $this->mockExecuteDrushCacheRebuild($localMachineHelper, $process);

        $this->executeCommand([], self::inputChooseEnvironment());

        $output = $this->getDisplay();
        $this->assertStringContainsString('composer.json file not found. Skipping composer install.', $output);
    }

    public function testNoComposer(): void
    {
        touch(Path::join($this->projectDir, 'composer.json'));
        $applications = $this->mockRequest('getApplications');
        $this->mockRequest('getApplicationByUuid', $applications[self::$INPUT_DEFAULT_CHOICE]->uuid);
        $environments = $this->mockRequest('getApplicationEnvironments', $applications[self::$INPUT_DEFAULT_CHOICE]->uuid);
        $this->createMockGitConfigFile();

        $localMachineHelper = $this->mockReadIdePhpVersion();
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $finder = $this->mockFinder();
        $localMachineHelper->getFinder()->willReturn($finder->reveal());

        $process = $this->mockProcess();
        $this->mockExecuteGitFetchAndCheckout($localMachineHelper, $process, $this->projectDir, $environments[self::$INPUT_DEFAULT_CHOICE]->vcs->path);
        $this->mockExecuteGitStatus(false, $localMachineHelper, $this->projectDir);
        $process = $this->mockProcess();
        $localMachineHelper
            ->commandExists('composer')
            ->willReturn(false)
            ->shouldBeCalled();
        $this->mockExecuteDrushExists($localMachineHelper);
        $this->mockExecuteDrushStatus($localMachineHelper, $this->projectDir);
        $this->mockExecuteDrushCacheRebuild($localMachineHelper, $process);

        $this->executeCommand([], self::inputChooseEnvironment());

        $output = $this->getDisplay();

        $this->assertStringContainsString('Composer not found. Skipping composer install.', $output);
    }

    public function testWithVendorDir(): void
    {
        touch(Path::join($this->projectDir, 'composer.json'));
        touch(Path::join($this->projectDir, 'vendor'));
        $applications = $this->mockRequest('getApplications');
        $this->mockRequest('getApplicationByUuid', $applications[self::$INPUT_DEFAULT_CHOICE]->uuid);
        $environments = $this->mockRequest('getApplicationEnvironments', $applications[self::$INPUT_DEFAULT_CHOICE]->uuid);
        $this->createMockGitConfigFile();

        $localMachineHelper = $this->mockReadIdePhpVersion();
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $finder = $this->mockFinder();
        $localMachineHelper->getFinder()->willReturn($finder->reveal());

        $process = $this->mockProcess();
        $this->mockExecuteGitFetchAndCheckout($localMachineHelper, $process, $this->projectDir, $environments[self::$INPUT_DEFAULT_CHOICE]->vcs->path);
        $this->mockExecuteGitStatus(false, $localMachineHelper, $this->projectDir);
        $process = $this->mockProcess();
        $this->mockExecuteComposerExists($localMachineHelper);
        $this->mockExecuteDrushExists($localMachineHelper);
        $this->mockExecuteDrushStatus($localMachineHelper, $this->projectDir);
        $this->mockExecuteDrushCacheRebuild($localMachineHelper, $process);

        $this->executeCommand([], self::inputChooseEnvironment());

        $output = $this->getDisplay();

        $this->assertStringContainsString('Composer dependencies already installed. Skipping composer install.', $output);
    }

    /**
     * @return string[][]
     */
    public static function providerTestMatchPhpVersion(): array
    {
        return [
            ['7.1'],
            ['7.2'],
            [''],
        ];
    }

    #[DataProvider('providerTestMatchPhpVersion')]
    public function testMatchPhpVersion(string $phpVersion): void
    {
        IdeHelper::setCloudIdeEnvVars();
        $this->application->addCommands([
            $this->injectCommand(IdePhpVersionCommand::class),
        ]);
        $this->command = $this->createCommand();
        $dir = '/home/ide/project';
        $this->createMockGitConfigFile();

        $localMachineHelper = $this->mockReadIdePhpVersion($phpVersion);
        $localMachineHelper->checkRequiredBinariesExist(["git"])
            ->shouldBeCalled();
        $finder = $this->mockFinder();
        $localMachineHelper->getFinder()->willReturn($finder->reveal());

        $process = $this->mockProcess();
        $this->mockExecuteGitFetchAndCheckout($localMachineHelper, $process, $dir, 'master');
        $this->mockExecuteGitStatus(false, $localMachineHelper, $dir);

        $environmentResponse = $this->getMockEnvironmentResponse();
        $environmentResponse->configuration->php->version = '7.1';
        $environmentResponse->sshUrl = $environmentResponse->ssh_url;
        $this->clientProphecy->request(
            'get',
            "/environments/" . $environmentResponse->id
        )
            ->willReturn($environmentResponse)
            ->shouldBeCalled();

        $this->executeCommand([
            '--dir' => $dir,
            '--no-scripts' => true,
            // @todo Execute ONLY match php aspect, not the code pull.
            'environmentId' => $environmentResponse->id,
        ], [
            // Choose an Acquia environment:
            self::$INPUT_DEFAULT_CHOICE,
            // Would you like to change the PHP version on this IDE to match the PHP version on ... ?
            'n',
        ]);

        $output = $this->getDisplay();
        IdeHelper::unsetCloudIdeEnvVars();
        $message = "Would you like to change the PHP version on this IDE to match the PHP version on the $environmentResponse->label ({$environmentResponse->configuration->php->version}) environment?";
        if ($phpVersion === '7.1') {
            $this->assertStringNotContainsString($message, $output);
        } else {
            $this->assertStringContainsString($message, $output);
        }
    }

    public function testMeoUuidDoesNotFallBackToV3(): void
    {
        // The v3 MEO fallback is scoped to remote:* commands. pull:code must
        // keep the v2 lookup so an unknown UUID fails clearly instead of
        // attempting a clone with an empty repository URL.
        $uuid = '3e8ecbec-ea7c-4260-8414-ef2938c859bc';
        $this->clientProphecy->request('get', "/environments/$uuid")
            ->willThrow(new ApiErrorException(
                (object) ['error' => 'not_found', 'message' => 'The ID is not a valid environment ID']
            ))
            ->shouldBeCalled();
        // The v3 endpoint must never be consulted for a non-remote command.
        $this->clientProphecy->request('get', "/v3/environments/$uuid")
            ->shouldNotBeCalled();

        $this->expectException(ApiErrorException::class);
        $this->expectExceptionMessage('The ID is not a valid environment ID');
        $this->executeCommand(['environmentId' => $uuid]);
    }

    protected function mockExecuteGitClone(
        ObjectProphecy $localMachineHelper,
        object $environmentsResponse,
        ObjectProphecy $process,
        mixed $dir,
        bool $printOutput = true
    ): void {
        $command = [
            'git',
            'clone',
            $environmentsResponse->vcs->url,
            $dir,
        ];
        $localMachineHelper->execute($command, Argument::type('callable'), null, $printOutput, null, ['GIT_SSH_COMMAND' => 'ssh -o StrictHostKeyChecking=accept-new'])
            ->willReturn($process->reveal())
            ->shouldBeCalled();
    }
}
