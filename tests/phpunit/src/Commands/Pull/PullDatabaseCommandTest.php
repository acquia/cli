<?php

declare(strict_types=1);

namespace Acquia\Cli\Tests\Commands\Pull;

use Acquia\Cli\Command\CommandBase;
use Acquia\Cli\Command\Pull\PullCommandBase;
use Acquia\Cli\Command\Pull\PullDatabaseCommand;
use Acquia\Cli\Exception\AcquiaCliException;
use Acquia\Cli\Helpers\SshHelper;
use Acquia\Cli\Output\Checklist;
use Acquia\Cli\Transformer\EnvironmentTransformer;
use AcquiaCloudApi\Response\SiteInstanceDatabaseBackupResponse;
use AcquiaCloudApi\Response\SiteInstanceDatabaseConnectionResponse;
use AcquiaCloudApi\Response\SiteInstanceDatabaseResponse;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * @property \Acquia\Cli\Command\Pull\PullDatabaseCommand $command
 */
class PullDatabaseCommandTest extends PullCommandTestBase
{
    /**
     * @return int[][]
     */
    public static function providerTestPullDatabaseWithInvalidSslCertificate(): array
    {
        return [[51], [60]];
    }

    protected function createCommand(): CommandBase
    {
        $this->httpClientProphecy = $this->prophet->prophesize(Client::class);

        return new PullDatabaseCommand(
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

    public function testPullDatabases(): void
    {
        $localMachineHelper = $this->mockLocalMachineHelper();
        // Force normal verbosity so printOutput should be false (> VERBOSITY_NORMAL)
        $this->output->setVerbosity(BufferedOutput::VERBOSITY_NORMAL);
        $this->mockExecuteMySqlConnect($localMachineHelper, true);
        $environment = $this->mockGetEnvironment();
        $sshHelper = $this->mockSshHelper();
        $this->mockListSites($sshHelper);
        $this->mockGetBackup($environment);
        $this->mockExecuteMySqlListTables($localMachineHelper, 'drupal');
        $fs = $this->prophet->prophesize(Filesystem::class);
        $this->mockExecuteMySqlDropDb($localMachineHelper, true, $fs);
        $this->mockExecuteMySqlImport($localMachineHelper, true, true, 'my_db', 'my_dbdev', 'drupal');
        $fs->remove(Argument::type('string'))->shouldBeCalled();
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();
        $this->mockExecuteDrushExists($localMachineHelper);
        $this->mockExecuteDrushStatus($localMachineHelper, $this->projectDir);
        $process = $this->mockProcess();
        $this->mockExecuteDrushUpdateDb($localMachineHelper, $process);
        $this->mockExecuteDrushCacheRebuild($localMachineHelper, $process);
        $this->mockExecuteDrushSqlSanitize($localMachineHelper, $process);

        $this->executeCommand([
            '--no-scripts' => false,
        ], self::inputChooseEnvironment());

        $output = $this->getDisplay();

        $this->assertStringContainsString('Select a Cloud Platform application:', $output);
        $this->assertStringContainsString('[0] Sample application 1', $output);
        $this->assertStringContainsString('Choose a Cloud Platform environment', $output);
        $this->assertStringContainsString('[0] Dev, dev (vcs: master)', $output);
        $this->assertStringContainsString('Choose a database [my_db (default)]:', $output);
        $this->assertStringContainsString('Using a database backup that is 1', $output);

        $checklistReflection = new \ReflectionProperty($this->command, 'checklist');
        $checklist = $checklistReflection->getValue($this->command);
        $checklistMessages = array_column($checklist->getItems(), 'message');
        $this->assertContains('Applying pending database updates via Drush', $checklistMessages);
    }

    public function testRunDrushDatabaseUpdatesFails(): void
    {
        $localMachineHelper = $this->mockLocalMachineHelper();
        (new \ReflectionProperty($this->command, 'drushHasActiveDatabaseConnection'))->setValue($this->command, true);
        (new \ReflectionProperty($this->command, 'dir'))->setValue($this->command, $this->projectDir);
        $this->mockExecuteDrushUpdateDb($localMachineHelper, $this->mockProcess(false));

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('Unable to apply database updates via Drush. error');
        (new \ReflectionMethod($this->command, 'runDrushDatabaseUpdates'))
            ->invoke($this->command, fn() => null, new Checklist($this->output));
    }

    public function testRunDrushCacheRebuildFails(): void
    {
        $localMachineHelper = $this->mockLocalMachineHelper();
        (new \ReflectionProperty($this->command, 'drushHasActiveDatabaseConnection'))->setValue($this->command, true);
        (new \ReflectionProperty($this->command, 'dir'))->setValue($this->command, $this->projectDir);
        $this->mockExecuteDrushCacheRebuild($localMachineHelper, $this->mockProcess(false));

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('Unable to rebuild Drupal caches via Drush. error');
        (new \ReflectionMethod($this->command, 'runDrushCacheClear'))
            ->invoke($this->command, fn() => null, new Checklist($this->output));
    }

    public function testRunDrushCacheRebuildViaCoreCli(): void
    {
        // On Drupal 11.4+, the core `dr` CLI exists and must be invoked at
        // its real location (read from composer.json's scaffold web-root),
        // not via the vendor/bin/dr proxy, whose path is frozen at composer
        // install time and breaks when a project renames its web root.
        $localMachineHelper = $this->mockLocalMachineHelper();
        (new \ReflectionProperty($this->command, 'drushHasActiveDatabaseConnection'))->setValue($this->command, true);
        (new \ReflectionProperty($this->command, 'dir'))->setValue($this->command, $this->projectDir);
        file_put_contents(Path::join($this->projectDir, 'composer.json'), json_encode([
            'extra' => ['drupal-scaffold' => ['locations' => ['web-root' => 'web/']]],
        ]));
        $drPath = Path::join($this->projectDir, 'web/core/scripts/dr');
        mkdir(dirname($drPath), 0777, true);
        touch($drPath);
        $localMachineHelper
            ->execute([
                'php',
                $drPath,
                'cache:rebuild',
                '--no-interaction',
                '--verbose',
            ], Argument::type('callable'), $this->projectDir, false)
            ->willReturn($this->mockProcess()->reveal())
            ->shouldBeCalled();

        (new \ReflectionMethod($this->command, 'runDrushCacheClear'))
            ->invoke($this->command, fn() => null, new Checklist($this->output));

        // Prophecy verifies the `php <web-root>/core/scripts/dr` invocation
        // via shouldBeCalled() on the mocked execute() above.
        $this->addToAssertionCount(1);
    }

    public function testRunDrushDatabaseUpdatesNoDbConnection(): void
    {
        $this->output->setVerbosity(BufferedOutput::VERBOSITY_VERBOSE);
        (new \ReflectionProperty($this->command, 'drushHasActiveDatabaseConnection'))->setValue($this->command, false);

        (new \ReflectionMethod($this->command, 'runDrushDatabaseUpdates'))
            ->invoke($this->command, fn() => null, new Checklist($this->output));

        $this->assertStringContainsString('Skipping updatedb', $this->output->fetch());
    }

    public function testPullProdDatabase(): void
    {
        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, true);
        $applications = $this->mockRequest('getApplications');
        $application = $this->mockRequest('getApplicationByUuid', $applications[self::$INPUT_DEFAULT_CHOICE]->uuid);
        $environments = $this->mockRequest('getApplicationEnvironments', $application->uuid);
        $environment = $environments[1];
        $sshHelper = $this->mockSshHelper();
        $process = $this->mockProcess();
        $process->getOutput()->willReturn('default')->shouldBeCalled();
        $sshHelper->executeCommand(Argument::type('string'), [
            'ls',
            '/mnt/files/site.prod/sites',
        ], false)
            ->willReturn($process->reveal())->shouldBeCalled();
        $this->mockGetBackup($environment);
        $this->mockExecuteMySqlListTables($localMachineHelper, 'drupal');
        $fs = $this->prophet->prophesize(Filesystem::class);
        $this->mockExecuteMySqlDropDb($localMachineHelper, true, $fs);
        $this->mockExecuteMySqlImport($localMachineHelper, true, true, 'my_db', 'my_dbprod', 'drupal', 'prod');
        $fs->remove(Argument::type('string'))->shouldBeCalled();
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();

        $this->executeCommand([
            '--no-scripts' => true,
        ], [
            // Would you like Acquia CLI to search for a Cloud application that matches your local git config?
            'n',
            // Select a Cloud Platform application:
            self::$INPUT_DEFAULT_CHOICE,
            // Would you like to link the project at ... ?
            'n',
            // Choose an Acquia environment:
            1,
        ], \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_NORMAL);

        $output = $this->getDisplay();

        $this->assertStringContainsString('Select a Cloud Platform application:', $output);
        $this->assertStringContainsString('[0] Sample application 1', $output);
        $this->assertStringContainsString('Choose a Cloud Platform environment', $output);
        $this->assertStringContainsString('[0] Dev, dev (vcs: master)', $output);
        $this->assertStringContainsString('Choose a database [my_db (default)]:', $output);
        $this->assertStringContainsString('Using a database backup that is 1', $output);
    }

    public function testPullDatabasesLocalConnectionFailure(): void
    {
        $this->mockGetEnvironment();
        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, false);

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('Unable to connect');
        $this->executeCommand([
            '--no-scripts' => true,
        ], self::inputChooseEnvironment(), \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_NORMAL);
    }

    public function testPullDatabaseNoPv(): void
    {
        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, true);
        $environment = $this->mockGetEnvironment();
        $sshHelper = $this->mockSshHelper();
        $this->mockListSites($sshHelper);
        $this->mockGetBackup($environment);
        $this->mockExecuteMySqlListTables($localMachineHelper, 'drupal');
        $fs = $this->prophet->prophesize(Filesystem::class);
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();
        $this->mockExecuteMySqlDropDb($localMachineHelper, true, $fs);
        $this->mockExecuteMySqlImport($localMachineHelper, true, false, 'my_db', 'my_dbdev', 'drupal');
        $fs->remove(Argument::type('string'))->shouldBeCalled();

        $this->executeCommand([
            '--no-scripts' => true,
        ], self::inputChooseEnvironment());

        $output = $this->getDisplay();

        $this->assertStringContainsString(' [WARNING] Install `pv` to see progress bar', $output);
    }

    public function testPullMultipleDatabases(): void
    {
        $this->setupPullDatabase(true, true, false, true, true);
        $inputs = [
            // Would you like Acquia CLI to search for a Cloud application that matches your local git config?
            'n',
            // Select a Cloud Platform application:
            0,
            // Would you like to link the project at ... ?
            'n',
            // Choose a Cloud Platform environment [Dev, dev (vcs: master)]:
            0,
            // Choose a site [jxr5000596dev (oracletest1.dev-profserv2.acsitefactory.com)]:
            0,
            // Choose databases. You may choose multiple. Use commas to separate choices. [profserv2 (default)]:
            '10,27',
        ];
        $this->executeCommand([
            '--multiple-dbs' => true,
            '--no-scripts' => true,
        ], $inputs);
    }

    public function testPullDatabasesOnDemand(): void
    {
        $this->setupPullDatabase(true, true, true);
        $inputs = self::inputChooseEnvironment();

        $this->executeCommand([
            '--no-scripts' => true,
            '--on-demand' => true,
        ], $inputs);

        $output = $this->getDisplay();

        $this->assertStringContainsString('Select a Cloud Platform application', $output);
        $this->assertStringContainsString('[0] Sample application 1', $output);
        $this->assertStringContainsString('Choose a Cloud Platform environment', $output);
        $this->assertStringContainsString('[0] Dev, dev (vcs: master)', $output);
        $this->assertStringContainsString('Choose a site [jxr5000596dev (oracletest1.dev-profserv2.acsitefactory.com)]:', $output);
        $this->assertStringContainsString('jxr5000596dev (oracletest1.dev-profserv2.acsitefactory.com)', $output);
    }

    public function testPullDatabasesOnDemandFail(): void
    {
        $this->setupPullDatabase(true, true, true, true, false, 0, true, false);
        $inputs = self::inputChooseEnvironment();

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('Cloud API failed to create a backup');
        $this->executeCommand([
            '--no-scripts' => true,
            '--on-demand' => true,
        ], $inputs);
    }

    public function testPullDatabasesNoExistingBackup(): void
    {
        $this->setupPullDatabase(true, true, true, true, false, 0, false);
        $inputs = self::inputChooseEnvironment();

        $this->executeCommand([
            '--no-scripts' => true,
        ], $inputs);

        $output = $this->getDisplay();

        $this->assertStringContainsString('Select a Cloud Platform application', $output);
        $this->assertStringContainsString('[0] Sample application 1', $output);
        $this->assertStringContainsString('Choose a Cloud Platform environment', $output);
        $this->assertStringContainsString('[0] Dev, dev (vcs: master)', $output);
        $this->assertStringContainsString('Choose a site [jxr5000596dev (oracletest1.dev-profserv2.acsitefactory.com)]:', $output);
        $this->assertStringContainsString('jxr5000596dev (oracletest1.dev-profserv2.acsitefactory.com)', $output);
        $this->assertStringContainsString('No existing backups found, creating an on-demand backup now.', $output);
    }

    public function testPullDatabasesSiteArgument(): void
    {
        $this->setupPullDatabase(true, true, false, false);
        $inputs = self::inputChooseEnvironment();

        $this->executeCommand([
            '--no-scripts' => true,
            'site' => 'jxr5000596dev',
        ], $inputs);

        $output = $this->getDisplay();

        $this->assertStringContainsString('Select a Cloud Platform application', $output);
        $this->assertStringContainsString('[0] Sample application 1', $output);
        $this->assertStringContainsString('Choose a Cloud Platform environment', $output);
        $this->assertStringContainsString('[0] Dev, dev (vcs: master)', $output);
        $this->assertStringNotContainsString('Choose a database', $output);
    }

    public function testPullDatabaseWithMySqlDropError(): void
    {
        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, true);
        $environment = $this->mockGetEnvironment();
        $sshHelper = $this->mockSshHelper();
        $this->mockListSites($sshHelper);
        $this->mockGetBackup($environment);
        $this->mockExecuteMySqlListTables($localMachineHelper, 'drupal');
        $fs = $this->prophet->prophesize(Filesystem::class);
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();
        $this->mockExecuteMySqlDropDb($localMachineHelper, false, $fs);

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('Unable to drop tables from database');
        $this->executeCommand([
            '--no-scripts' => true,
        ], self::inputChooseEnvironment());
    }

    public function testPullDatabaseWithMySqlImportError(): void
    {
        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, true);
        $environment = $this->mockGetEnvironment();
        $sshHelper = $this->mockSshHelper();
        $this->mockListSites($sshHelper);
        $this->mockGetBackup($environment);
        $this->mockExecuteMySqlListTables($localMachineHelper, 'drupal');
        $fs = $this->prophet->prophesize(Filesystem::class);
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();
        $this->mockExecuteMySqlDropDb($localMachineHelper, true, $fs);
        $this->mockExecuteMySqlImport($localMachineHelper, false, true, 'my_db', 'my_dbdev', 'drupal');

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('Unable to import local database');
        $this->executeCommand([
            '--no-scripts' => true,
        ], self::inputChooseEnvironment());
    }

    #[DataProvider('providerTestPullDatabaseWithInvalidSslCertificate')]
    public function testPullDatabaseWithInvalidSslCertificate(int $errorCode): void
    {
        $this->setupPullDatabase(true, false, false, true, false, $errorCode);
        $inputs = self::inputChooseEnvironment();

        $this->executeCommand(['--no-scripts' => true], $inputs);
        $output = $this->getDisplay();
        $this->assertStringContainsString('The certificate for www.example.com is invalid.', $output);
        $this->assertStringContainsString('Trying alternative host other.example.com', $output);
    }

    protected function setupPullDatabase(bool $mysqlConnectSuccessful, bool $mockIdeFs = false, bool $onDemand = false, bool $mockGetAcsfSites = true, bool $multiDb = false, int $curlCode = 0, bool $existingBackups = true, bool $onDemandSuccess = true): void
    {
        $applicationsResponse = $this->mockApplicationsRequest();
        $this->mockApplicationRequest();
        $environmentsResponse = $this->mockAcsfEnvironmentsRequest($applicationsResponse);
        $selectedEnvironment = $environmentsResponse->_embedded->items[0];
        $this->createMockGitConfigFile();

        $databasesResponse = $this->mockAcsfDatabasesResponse($selectedEnvironment);
        $databaseResponse = $databasesResponse[array_search('jxr5000596dev', array_column($databasesResponse, 'name'), true)];
        $selectedDatabase = $databaseResponse;

        if ($multiDb) {
            $databaseResponse2 = $databasesResponse[array_search('profserv2', array_column($databasesResponse, 'name'), true)];
            $databaseBackupsResponse2 = $this->mockDatabaseBackupsResponse($selectedEnvironment, $databaseResponse2->name, 1, $existingBackups);
            $this->mockDownloadBackup($databaseResponse2, $selectedEnvironment, $databaseBackupsResponse2->_embedded->items[0], $curlCode);
        }

        $sshHelper = $this->mockSshHelper();
        if ($mockGetAcsfSites) {
            $this->mockGetAcsfSites($sshHelper);
        }

        if ($onDemand) {
            $backupResponse = $this->mockDatabaseBackupCreateResponse($selectedEnvironment, $selectedDatabase->name);
            // Cloud API does not provide the notification UUID as part of the backup response, so we must hardcode it.
            $this->mockNotificationResponseFromObject($backupResponse, $onDemandSuccess);
        }

        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, $mysqlConnectSuccessful);

        if (!$onDemandSuccess) {
            return;
        }

        $databaseBackupsResponse = $this->mockDatabaseBackupsResponse($selectedEnvironment, $databaseResponse->name, 1, $existingBackups);
        $this->mockDownloadBackup($databaseResponse, $selectedEnvironment, $databaseBackupsResponse->_embedded->items[0], $curlCode);

        $fs = $this->prophet->prophesize(Filesystem::class);
        // Set up file system.
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();

        // Mock IDE filesystem.
        if ($mockIdeFs) {
            $this->mockDrupalSettingsRefresh($localMachineHelper);
        }
        $this->mockSettingsFiles($fs);

        // Database.
        $this->mockExecuteMySqlListTables($localMachineHelper);
        $this->mockExecuteMySqlDropDb($localMachineHelper, true, $fs);
        $this->mockExecuteMySqlImport($localMachineHelper, true, true);
        if ($multiDb) {
            $this->mockExecuteMySqlListTables($localMachineHelper, 'drupal');
            $this->mockExecuteMySqlImport($localMachineHelper, true, true, 'profserv2', 'profserv2dev', 'drupal');
        }
    }

    protected function mockSshHelper(): ObjectProphecy|SshHelper
    {
        $sshHelper = parent::mockSshHelper();
        $this->command->sshHelper = $sshHelper->reveal();
        return $sshHelper;
    }

    public function testDownloadProgressDisplay(): void
    {
        $output = new BufferedOutput();
        $progress = null;
        PullCommandBase::displayDownloadProgress(100, 0, $progress, $output);
        $this->assertStringContainsString('0/100 [💧---------------------------]   0%', $output->fetch());

        // Disable time-based redraw throttling so subsequent progress updates
        // are always displayed, deterministically.
        $progress->minSecondsBetweenRedraws(0);
        PullCommandBase::displayDownloadProgress(100, 50, $progress, $output);
        $this->assertStringContainsString('50/100 [==============💧-------------]  50%', $output->fetch());

        PullCommandBase::displayDownloadProgress(100, 100, $progress, $output);
        $this->assertStringContainsString('100/100 [============================] 100%', $output->fetch());
    }

    public function testPullNode(): void
    {
        $applications = $this->mockRequest('getApplications');
        $application = $this->mockRequest('getApplicationByUuid', $applications[self::$INPUT_DEFAULT_CHOICE]->uuid);
        $tamper = function ($responses): void {
            foreach ($responses as $response) {
                $response->type = 'node';
            }
        };
        $this->mockRequest('getApplicationEnvironments', $application->uuid, null, null, $tamper);

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('No compatible environments found');
        $this->executeCommand([
            '--no-scripts' => true,
        ], [
            // Would you like Acquia CLI to search for a Cloud application that matches your local git config?
            'n',
            // Select a Cloud Platform application:
            self::$INPUT_DEFAULT_CHOICE,
            // Would you like to link the project at ... ?
            'n',
            // Choose an Acquia environment:
            1,
        ]);
    }

    public function testPullDatabasesWithCodebaseUuid(): void
    {
        $codebaseUuid = '11111111-041c-44c7-a486-7972ed2cafc8';
        self::SetEnvVars(['AH_CODEBASE_UUID' => $codebaseUuid]);

        // Mock the codebase returned from /codebases/{uuid}.
        $codebase = $this->getMockCodeBaseResponse();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid)
            ->willReturn($codebase);

        // // Build one codebase environment (so prompt is skipped).
        $codebaseEnv = $this->getMockCodeBaseEnvironment();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid . '/environments')
            ->willReturn([$codebaseEnv])
            ->shouldBeCalled();

        $codeabaseSites = $this->getMockCodeBaseSites();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid . '/sites')
            ->willReturn($codeabaseSites);
        $siteInstance = $this->getMockSiteInstanceResponse();

        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc')
            ->willReturn($siteInstance)
            ->shouldBeCalled();
        $siteId = '8979a8ac-80dc-4df8-b2f0-6be36554a370';
        $site = $this->getMockSite();
        $this->clientProphecy->request('get', '/sites/' . $siteId)
            ->willReturn($site)
            ->shouldBeCalled();
        $siteInstanceDatabase = $this->getMockSiteInstanceDatabaseResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database')
            ->willReturn($siteInstanceDatabase)
            ->shouldBeCalled();
        $siteInstanceDatabaseConnection = $this->getMockSiteInstanceDatabaseConnectionResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/connection')
            ->willReturn($siteInstanceDatabaseConnection)
            ->shouldBeCalled();
        $createSiteInstanceDatabaseBackup = $this->getMockSiteInstanceDatabaseBackupsResponse('post', '201');
        $this->clientProphecy->request('post', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/backups')
            ->willReturn($createSiteInstanceDatabaseBackup);
        $siteInstanceDatabaseBackups = $this->getMockSiteInstanceDatabaseBackupsResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/backups')
            ->willReturn($siteInstanceDatabaseBackups->_embedded->items)
            ->shouldBeCalled();

        $url = "https://environment-service-php.acquia.com/api/environments/d3f7270e-c45f-4801-9308-5e8afe84a323/";
        $this->mockDownloadCodebaseBackup(EnvironmentTransformer::transformSiteInstanceDatabase(new SiteInstanceDatabaseResponse($siteInstanceDatabase), new SiteInstanceDatabaseConnectionResponse($siteInstanceDatabaseConnection)), $url, EnvironmentTransformer::transformSiteInstanceDatabaseBackup(new SiteInstanceDatabaseBackupResponse($siteInstanceDatabaseBackups->_embedded->items[0])));

        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, true);
        $this->mockExecuteMySqlListTables($localMachineHelper, 'example');
        $fs = $this->prophet->prophesize(Filesystem::class);
        $this->mockExecuteMySqlDropDb($localMachineHelper, true, $fs);
        $this->mockExecuteMySqlImport($localMachineHelper, true, true, 'example', 'dbexample', 'example', 'environment_3e8ecbec-ea7c-4260-8414-ef2938c859bc', '2025-04-01T13:01:06.603Z');
        $fs->remove(Argument::type('string'))->shouldBeCalled();
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();
        // $this->mockExecuteDrushExists($localMachineHelper);
        // $this->mockExecuteDrushStatus($localMachineHelper, $this->projectDir);
        // $process = $this->mockProcess();
        // $this->mockExecuteDrushCacheRebuild($localMachineHelper, $process);
        // $this->mockExecuteDrushSqlSanitize($localMachineHelper, $process);
        $inputs = self::inputChooseEnvironment();

        $this->executeCommand([
            '--no-scripts' => true,
            '--on-demand' => false,
        ], $inputs);

        $output = $this->getDisplay();

        $this->assertStringContainsString('Detected Codebase UUID:', $output);
        $this->assertStringContainsString('Using codebase: Test codebase with attached application', $output);
        $this->assertStringContainsString('Connecting to database drupal', $output);

        // NEW: prove that progress actually rendered
        // $this->assertStringContainsString('0/100 [', $output);
        // $this->assertStringContainsString('50/100 [', $output);.
        $this->assertStringContainsString('100/100 [', $output);

        // Verify that the codebase database path was taken (both codebaseUuid AND siteId must be set)
        // This assertion would fail if the LogicalAnd mutation changes the condition.
        $this->assertStringNotContainsString('Choose a database', $output);

        self::unsetEnvVars(['AH_CODEBASE_UUID']);
    }

    /**
     * CRITICAL: Test that kills the LogicalAnd (&&) -> LogicalOr (||) mutation in determineCloudDatabases.
     *
     * This test creates a scenario where $this->siteId is set but codebaseUuid is null.
     * With && (correct): null && "value" = false, so regular ACSF path is used
     * With || (mutant): null || "value" = true, so codebase path is attempted
     *
     * The mutant MUST fail because it would call getSiteInstanceDatabase() without
     * the required codebase-specific API mocks, causing the test to fail.
     */
    public function testPullDatabasesKillsLogicalAndMutation(): void
    {
        // CRITICAL: Ensure codebaseUuid is null/empty.
        self::unsetEnvVars(['AH_CODEBASE_UUID']);

        // Set siteId using reflection to simulate the || mutation scenario.
        $reflection = new \ReflectionClass($this->command);
        $siteIdProperty = $reflection->getProperty('siteId');
        $siteIdProperty->setValue($this->command, '8979a8ac-80dc-4df8-b2f0-6be36554a370');

        // IMPORTANT: Only mock ACSF database calls, NOT codebase-specific calls
        // This ensures the mutant would fail when trying to call getSiteInstanceDatabase.
        $this->setupPullDatabase(true, true, false, false);
        $inputs = self::inputChooseEnvironment();

        // If mutation is active (||), this would fail because getSiteInstanceDatabase
        // would be called without proper mocks for /site-instances/* endpoints.
        $this->executeCommand([
            '--no-scripts' => true,
            'site' => 'jxr5000596dev',
        ], $inputs);

        $output = $this->getDisplay();

        // These assertions prove the ACSF path was used (not codebase path)
        $this->assertStringNotContainsString('Detected Codebase UUID', $output);
        $this->assertStringContainsString('Downloading', $output);

        // The mutant (||) would cause getSiteInstanceDatabase() to be called,
        // which would fail due to missing API mocks.
    }

    public function testPullDatabasesWithCodebaseUuidOnDemand(): void
    {
        $codebaseUuid = '11111111-041c-44c7-a486-7972ed2cafc8';
        self::SetEnvVars(['AH_CODEBASE_UUID' => $codebaseUuid]);

        // Mock the codebase returned from /codebases/{uuid}.
        $codebase = $this->getMockCodeBaseResponse();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid)
            ->willReturn($codebase);

        // // Build one codebase environment (so prompt is skipped).
        $codebaseEnv = $this->getMockCodeBaseEnvironment();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid . '/environments')
            ->willReturn([$codebaseEnv])
            ->shouldBeCalled();

        $codeabaseSites = $this->getMockCodeBaseSites();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid . '/sites')
            ->willReturn($codeabaseSites);
        $siteInstance = $this->getMockSiteInstanceResponse();

        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc')
            ->willReturn($siteInstance)
            ->shouldBeCalled();
        $siteId = '8979a8ac-80dc-4df8-b2f0-6be36554a370';
        $site = $this->getMockSite();
        $this->clientProphecy->request('get', '/sites/' . $siteId)
            ->willReturn($site)
            ->shouldBeCalled();
        $siteInstanceDatabase = $this->getMockSiteInstanceDatabaseResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database')
            ->willReturn($siteInstanceDatabase)
            ->shouldBeCalled();
        $siteInstanceDatabaseConnection = $this->getMockSiteInstanceDatabaseConnectionResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/connection')
            ->willReturn($siteInstanceDatabaseConnection)
            ->shouldBeCalled();
        $createSiteInstanceDatabaseBackup = $this->getMockSiteInstanceDatabaseBackupsResponse('post', '201');
        $this->clientProphecy->request('post', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/backups')
            ->willReturn($createSiteInstanceDatabaseBackup)
            ->shouldBeCalled();
        $siteInstanceDatabaseBackups = $this->getMockSiteInstanceDatabaseBackupsResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/backups')
            ->willReturn($siteInstanceDatabaseBackups->_embedded->items)
            ->shouldBeCalled();

        $url = "https://environment-service-php.acquia.com/api/environments/d3f7270e-c45f-4801-9308-5e8afe84a323/";
        $this->mockDownloadCodebaseBackup(EnvironmentTransformer::transformSiteInstanceDatabase(new SiteInstanceDatabaseResponse($siteInstanceDatabase), new SiteInstanceDatabaseConnectionResponse($siteInstanceDatabaseConnection)), $url, EnvironmentTransformer::transformSiteInstanceDatabaseBackup(new SiteInstanceDatabaseBackupResponse($siteInstanceDatabaseBackups->_embedded->items[0])));

        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, true);
        $this->mockExecuteMySqlListTables($localMachineHelper, 'example');
        $fs = $this->prophet->prophesize(Filesystem::class);
        $this->mockExecuteMySqlDropDb($localMachineHelper, true, $fs);
        $this->mockExecuteMySqlImport($localMachineHelper, true, true, 'example', 'dbexample', 'example', 'environment_3e8ecbec-ea7c-4260-8414-ef2938c859bc', '2025-04-01T13:01:06.603Z');
        $fs->remove(Argument::type('string'))->shouldBeCalled();
        $localMachineHelper->getFilesystem()->willReturn($fs)->shouldBeCalled();
        // $this->mockExecuteDrushExists($localMachineHelper);
        // $this->mockExecuteDrushStatus($localMachineHelper, $this->projectDir);
        // $process = $this->mockProcess();
        // $this->mockExecuteDrushCacheRebuild($localMachineHelper, $process);
        // $this->mockExecuteDrushSqlSanitize($localMachineHelper, $process);
        $inputs = self::inputChooseEnvironment();

        $this->executeCommand([
            '--no-scripts' => true,
            '--on-demand' => true,
        ], $inputs);

        $output = $this->getDisplay();

        $this->assertStringContainsString('Detected Codebase UUID:', $output);
        $this->assertStringContainsString('Using codebase: Test codebase with attached application', $output);
        $this->assertStringContainsString('Connecting to database drupal', $output);

        // NEW: prove that progress actually rendered
        // $this->assertStringContainsString('0/100 [', $output);
        // $this->assertStringContainsString('50/100 [', $output);.
        $this->assertStringContainsString('100/100 [', $output);

        // Verify that the codebase database path was taken (both codebaseUuid AND siteId must be set)
        // This assertion would fail if the LogicalAnd mutation changes the condition.
        $this->assertStringNotContainsString('Choose a database', $output);

        self::unsetEnvVars(['AH_CODEBASE_UUID']);
    }

    /**
     * Tests that a codebase backup response without a download link
     * throws AcquiaCliException before attempting any HTTP download.
     */
    public function testPullDatabasesCodebaseBackupMissingDownloadUrl(): void
    {
        $codebaseUuid = '11111111-041c-44c7-a486-7972ed2cafc8';
        self::SetEnvVars(['AH_CODEBASE_UUID' => $codebaseUuid]);

        $codebase = $this->getMockCodeBaseResponse();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid)
            ->willReturn($codebase);

        $codebaseEnv = $this->getMockCodeBaseEnvironment();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid . '/environments')
            ->willReturn([$codebaseEnv])
            ->shouldBeCalled();

        $codeabaseSites = $this->getMockCodeBaseSites();
        $this->clientProphecy->request('get', '/codebases/' . $codebaseUuid . '/sites')
            ->willReturn($codeabaseSites);
        $siteInstance = $this->getMockSiteInstanceResponse();

        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc')
            ->willReturn($siteInstance)
            ->shouldBeCalled();
        $siteId = '8979a8ac-80dc-4df8-b2f0-6be36554a370';
        $site = $this->getMockSite();
        $this->clientProphecy->request('get', '/sites/' . $siteId)
            ->willReturn($site)
            ->shouldBeCalled();
        $siteInstanceDatabase = $this->getMockSiteInstanceDatabaseResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database')
            ->willReturn($siteInstanceDatabase)
            ->shouldBeCalled();
        $siteInstanceDatabaseConnection = $this->getMockSiteInstanceDatabaseConnectionResponse();
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/connection')
            ->willReturn($siteInstanceDatabaseConnection)
            ->shouldBeCalled();
        $createSiteInstanceDatabaseBackup = $this->getMockSiteInstanceDatabaseBackupsResponse('post', '201');
        $this->clientProphecy->request('post', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/backups')
            ->willReturn($createSiteInstanceDatabaseBackup)
            ->shouldBeCalled();

        // Return a backup response WITHOUT the download link.
        $backupWithoutDownload = (object)[
            'created_at' => '2025-04-01T13:01:06.603Z',
            'database_id' => 'b0c9dff7-56b6-4c0d-bad0-0e6593f66cd3',
            'id' => 'e0c9dff7-56b6-4c0d-bad0-0e6593f66cd3',
            '_links' => (object)[
                'self' => (object)[
                    'href' => 'https://environment-service-php.acquia.com/api/site-instances/3e8ecbec-ea7c-4260-8414-ef2938c859bc.d3f7270e-c45f-4801-9308-5e8afe84a323/database/backups/a0c9dff7-56b6-4c0d-bad0-0e6593f66cd3',
                ],
            ],
        ];
        $this->clientProphecy->request('get', '/site-instances/8979a8ac-80dc-4df8-b2f0-6be36554a370.3e8ecbec-ea7c-4260-8414-ef2938c859bc/database/backups')
            ->willReturn([$backupWithoutDownload])
            ->shouldBeCalled();

        // Mock the client options that are set before the download URL check.
        $this->clientProphecy->addOption('sink', Argument::type('string'))->shouldBeCalled();
        $this->clientProphecy->addOption('curl.options', Argument::type('array'))->shouldBeCalled();
        $this->clientProphecy->addOption('progress', Argument::that(static fn($v) => is_callable($v)))->shouldBeCalled();
        $this->clientProphecy->addOption('on_stats', Argument::that(static fn($v) => is_callable($v)))->shouldBeCalled();

        $localMachineHelper = $this->mockLocalMachineHelper();
        $this->mockExecuteMySqlConnect($localMachineHelper, true);

        // No HTTP download should be attempted.
        $this->httpClientProphecy->request('GET', Argument::any(), Argument::any())->shouldNotBeCalled();

        $inputs = self::inputChooseEnvironment();

        $this->expectException(AcquiaCliException::class);
        $this->expectExceptionMessage('Cloud API failed to provide a valid backup download URL');
        $this->executeCommand([
            '--no-scripts' => true,
            '--on-demand' => true,
        ], $inputs);
    }

    /**
     * Test catch block in getSiteInstanceDatabaseConnection method.
     * Covers the logger->debug() line when an exception is caught.
     */
    public function testGetSiteInstanceDatabaseConnectionCatchBlock(): void
    {
        // Mock the client to throw an exception.
        $this->clientProphecy->request('get', Argument::containingString('/site-instances/'))
            ->willThrow(new \Exception('API Connection Error'))
            ->shouldBeCalled();

        // Use reflection to call the private method (PHP 8.1+ doesn't need setAccessible).
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('getSiteInstanceDatabaseConnection');

        // Call the method - it should catch the exception and return null.
        $result = $method->invoke($this->command, 'test-site-uuid', 'test-env-uuid');

        // Assert null is returned when exception is caught.
        $this->assertNull($result);
    }

    /**
     * Test catch block in getSiteInstanceDatabase method.
     * Covers the logger->debug() line when an exception is caught.
     */
    public function testGetSiteInstanceDatabaseCatchBlock(): void
    {
        // Mock the client to throw an exception.
        $this->clientProphecy->request('get', Argument::containingString('/site-instances/'))
            ->willThrow(new \Exception('API Error'))
            ->shouldBeCalled();

        // Use reflection to call the private method (PHP 8.1+ doesn't need setAccessible).
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('getSiteInstanceDatabase');

        // Call the method - it should catch the exception and return null.
        $result = $method->invoke($this->command, 'test-site-uuid', 'test-env-uuid');

        // Assert null is returned when exception is caught.
        $this->assertNull($result);
    }
}
