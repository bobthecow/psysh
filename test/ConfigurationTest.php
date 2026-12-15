<?php

/*
 * This file is part of Psy Shell.
 *
 * (c) 2012-2026 Justin Hileman
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Psy\Test;

use Psy\CodeCleaner;
use Psy\Configuration;
use Psy\ExecutionLoop\ProcessForker;
use Psy\ManualUpdater;
use Psy\Output\PassthruPager;
use Psy\Output\ShellOutput;
use Psy\Readline\Interactive\Input\History;
use Psy\Readline\InteractiveReadline;
use Psy\VersionUpdater\GitHubChecker;
use Psy\VersionUpdater\NoopChecker;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

class ConfigurationTest extends TestCase
{
    private function getConfig($configFile = null)
    {
        return new Configuration([
            'configFile' => $configFile ?: __DIR__.'/Fixtures/empty.php',
        ]);
    }

    /**
     * Redirect error output to a buffer so warnings don't leak to stderr.
     *
     * @return BufferedOutput the buffer, for asserting warning content
     */
    private function captureErrorOutput(Configuration $config): BufferedOutput
    {
        $buffer = new BufferedOutput();
        $config->getOutput()->setErrorOutput($buffer);

        return $buffer;
    }

    public function testDefaults()
    {
        $config = $this->getConfig();

        $this->assertSame(\function_exists('readline'), $config->hasReadline());
        $this->assertSame(\function_exists('readline'), $config->useReadline());
        $this->assertSame(ProcessForker::isSupported(), $config->hasPcntl());
        $this->assertSame($config->hasPcntl(), $config->usePcntl());
        $this->assertFalse($config->requireSemicolons());
        $this->assertSame(\PHP_VERSION_ID >= 80500, $config->rewriteBackticks());
        $this->assertFalse($config->semicolonsSuppressReturn());
        $this->assertNull($config->clipboardCommand());
        $this->assertSame(Configuration::COLOR_MODE_AUTO, $config->colorMode());
        $this->assertFalse($config->useDeprecatedMultilineStrings());
        $this->assertNull($config->getStartupMessage());
    }

    public function testGettersAndSetters()
    {
        $config = $this->getConfig();

        $this->assertNull($config->getDataDir());
        $config->setDataDir('wheee');
        $this->assertSame('wheee', $config->getDataDir());

        $this->assertNull($config->getConfigDir());
        $config->setConfigDir('wheee');
        $this->assertSame('wheee', $config->getConfigDir());

        $this->assertNull($config->clipboardCommand());
        $config->setClipboardCommand('pbcopy');
        $this->assertSame('pbcopy', $config->clipboardCommand());

        $config->setSemicolonsSuppressReturn(Configuration::SEMICOLONS_SUPPRESS_RETURN_DOUBLE);
        $this->assertSame(Configuration::SEMICOLONS_SUPPRESS_RETURN_DOUBLE, $config->semicolonsSuppressReturn());

        $config->setUseDeprecatedMultilineStrings(true);
        $this->assertTrue($config->useDeprecatedMultilineStrings());
    }

    public function testSemicolonsSuppressReturnSetterRejectsStringBooleanAliases()
    {
        $config = $this->getConfig();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Accepted values: true, false, 'double'");

        $config->setSemicolonsSuppressReturn('true');
    }

    public function testGetRuntimeDir()
    {
        $dirName = TempPaths::reserve('psysh-test-config-');

        $config = $this->getConfig();
        $config->setRuntimeDir($dirName);

        $this->assertSame($config->getRuntimeDir(false), $dirName);
        $this->assertDirectoryDoesNotExist($dirName);

        $this->assertSame($config->getRuntimeDir(true), $dirName);
        $this->assertDirectoryExists($dirName);
    }

    public function testLoadConfig()
    {
        $config = $this->getConfig();
        $cleaner = new CodeCleaner();
        $pager = new PassthruPager(new ConsoleOutput());

        $config->loadConfig([
            'useReadline'                   => false,
            'usePcntl'                      => false,
            'codeCleaner'                   => $cleaner,
            'pager'                         => $pager,
            'clipboardCommand'              => 'pbcopy',
            'useDeprecatedMultilineStrings' => true,
            'requireSemicolons'             => true,
            'semicolonsSuppressReturn'      => Configuration::SEMICOLONS_SUPPRESS_RETURN_DOUBLE,
            'errorLoggingLevel'             => \E_ERROR | \E_WARNING,
            'colorMode'                     => Configuration::COLOR_MODE_FORCED,
            'startupMessage'                => 'Psysh is awesome!',
        ]);

        $this->assertFalse($config->useReadline());
        $this->assertFalse($config->usePcntl());
        $this->assertSame($cleaner, $config->getCodeCleaner());
        $this->assertSame($pager, $config->getPager());
        $this->assertSame('pbcopy', $config->clipboardCommand());
        $this->assertTrue($config->useDeprecatedMultilineStrings());
        $this->assertTrue($config->requireSemicolons());
        $this->assertSame(Configuration::SEMICOLONS_SUPPRESS_RETURN_DOUBLE, $config->semicolonsSuppressReturn());
        $this->assertSame(\E_ERROR | \E_WARNING, $config->errorLoggingLevel());
        $this->assertSame(Configuration::COLOR_MODE_FORCED, $config->colorMode());
        $this->assertSame('Psysh is awesome!', $config->getStartupMessage());
    }

    public function testLoadConfigFile()
    {
        $config = $this->getConfig(__DIR__.'/Fixtures/config.php');

        $runtimeDir = $this->joinPath(\realpath(\sys_get_temp_dir()), 'psysh-test', 'withconfig', 'temp');

        $this->assertStringStartsWith($runtimeDir, \realpath($config->getTempFile('foo', 123)));
        $this->assertStringStartsWith($runtimeDir, \realpath(\dirname($config->getPipe('pipe', 123))));
        $this->assertStringStartsWith($runtimeDir, \realpath($config->getRuntimeDir()));

        $this->assertSame(\function_exists('readline'), $config->useReadline());
        $this->assertFalse($config->usePcntl());
        $this->assertSame(\E_ALL & ~\E_NOTICE, $config->errorLoggingLevel());
    }

    public function testLoadLocalConfigFile()
    {
        $oldPwd = \getcwd();
        \chdir(\realpath(__DIR__.'/Fixtures/project/'));

        $config = new Configuration(['trustProject' => true]);

        // When no configuration file is specified local project config is merged
        $this->assertTrue($config->requireSemicolons());
        $this->assertFalse($config->useUnicode());

        $config = new Configuration([
            'configFile'   => __DIR__.'/Fixtures/config.php',
            'trustProject' => true,
        ]);

        // Defining a configuration file skips loading local project config
        $this->assertFalse($config->requireSemicolons());
        $this->assertTrue($config->useUnicode());

        \chdir($oldPwd);
    }

    public function testLocalConfigSkippedWhenUntrusted()
    {
        $oldPwd = \getcwd();
        $tmpConfigDir = TempPaths::reserve('psysh-test-config-');

        try {
            \chdir(\realpath(__DIR__.'/Fixtures/project/'));

            $config = new Configuration([
                'configDir'    => $tmpConfigDir,
                'trustProject' => Configuration::PROJECT_TRUST_PROMPT,
            ]);

            // Untrusted local config should not be loaded by default
            $this->assertFalse($config->requireSemicolons());
            $this->assertTrue($config->useUnicode());
        } finally {
            \chdir($oldPwd);
        }
    }

    public function testNonInteractiveWarningForUntrustedLocalConfig()
    {
        $oldPwd = \getcwd();
        $tmpConfigDir = TempPaths::reserve('psysh-test-config-');

        try {
            \chdir(\realpath(__DIR__.'/Fixtures/project/'));

            $config = new Configuration([
                'configDir'    => $tmpConfigDir,
                'trustProject' => Configuration::PROJECT_TRUST_PROMPT,
            ]);

            $config->setInteractiveMode(Configuration::INTERACTIVE_MODE_DISABLED);
            $errorOutput = $this->captureErrorOutput($config);

            $input = new StringInput('');
            $input->setInteractive(false);

            $config->loadLocalConfigWithPrompt($input, $config->getOutput());

            $this->assertStringContainsString('Restricted Mode: skipping untrusted project features', $errorOutput->fetch());
            $this->assertFalse($config->requireSemicolons());
            $this->assertTrue($config->useUnicode());
        } finally {
            \chdir($oldPwd);
        }
    }

    public function testNonInteractiveWarningForUntrustedWarmAutoload()
    {
        $config = $this->getConfig();
        $config->setWarmAutoload(true);
        $config->setInteractiveMode(Configuration::INTERACTIVE_MODE_DISABLED);
        $errorOutput = $this->captureErrorOutput($config);

        $input = new StringInput('');
        $input->setInteractive(false);

        $config->loadLocalConfigWithPrompt($input, $config->getOutput());

        $this->assertStringContainsString('Restricted Mode: skipping untrusted project features', $errorOutput->fetch());
    }

    public function testInteractivePromptIncludesWarmAutoloadForUntrustedProject()
    {
        $oldPwd = \getcwd();
        $projectDir = TempPaths::directory('psysh-test-config-autoload-prompt-');

        @\mkdir($projectDir.'/vendor', 0700, true);
        @\file_put_contents($projectDir.'/vendor/autoload.php', "<?php\n");
        @\file_put_contents($projectDir.'/composer.json', "{\n  \"name\": \"psysh/test-project\"\n}\n");

        try {
            \chdir($projectDir);

            $config = new Configuration([
                'configFile'      => __DIR__.'/Fixtures/empty.php',
                'configDir'       => TempPaths::directory('psysh-test-config-dir-'),
                'dataDir'         => TempPaths::directory('psysh-test-data-dir-'),
                'runtimeDir'      => TempPaths::directory('psysh-test-runtime-dir-'),
                'interactiveMode' => Configuration::INTERACTIVE_MODE_FORCED,
                'trustProject'    => Configuration::PROJECT_TRUST_PROMPT,
            ]);
            $config->setWarmAutoload(true);

            $input = new StringInput('');
            $input->setInteractive(true);
            $stream = \fopen('php://memory', 'r+');
            \fwrite($stream, "n\n");
            \rewind($stream);
            $input->setStream($stream);

            $output = new BufferedOutput();
            $config->loadLocalConfigWithPrompt($input, $output);

            $display = $output->fetch();
            $this->assertStringContainsString('Trusting this project would enable:', $display);
            $this->assertStringContainsString('Project autoload (vendor/autoload.php)', $display);
        } finally {
            \chdir($oldPwd);
        }
    }

    public function testUnknownConfigFileThrowsException()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid configuration file specified');

        $config = new Configuration(['configFile' => __DIR__.'/not/a/real/config.php']);

        $this->fail();
    }

    public function testBaseDirConfigIsDeprecated()
    {
        $this->expectException(\Psy\Exception\DeprecatedException::class);
        $config = new Configuration(['baseDir' => 'fake']);

        $this->fail();
    }

    private function joinPath(...$parts)
    {
        return \implode(\DIRECTORY_SEPARATOR, $parts);
    }

    public function testConfigIncludes()
    {
        $config = new Configuration([
            'defaultIncludes' => ['/file.php'],
            'configFile'      => __DIR__.'/Fixtures/empty.php',
        ]);

        $includes = $config->getDefaultIncludes();
        $this->assertCount(1, $includes);
        $this->assertSame('/file.php', $includes[0]);
    }

    public function testGetOutput()
    {
        $config = $this->getConfig();
        $output = $config->getOutput();

        $this->assertInstanceOf(ShellOutput::class, $output);
    }

    public function testSetThemeNoopsWhenEffectiveThemeIsUnchanged()
    {
        $config = $this->getConfig();
        $theme = $config->theme();

        $config->setTheme('modern');
        $this->assertSame($theme, $config->theme());

        $classicConfig = $this->getConfig();
        $classicConfig->setPrompt('>>> ');
        $classicTheme = $classicConfig->theme();

        $classicConfig->setTheme('classic');
        $this->assertSame($classicTheme, $classicConfig->theme());
    }

    public function testSetThemeReplacesThemeWhenEffectiveThemeChanges()
    {
        $config = $this->getConfig();
        $theme = $config->theme();

        $config->setTheme('compact');
        $this->assertNotSame($theme, $config->theme());
        $this->assertSame('compact', $config->theme()->getName());
    }

    public function getOutputDecoratedProvider()
    {
        return [
            'auto' => [
                null,
                Configuration::COLOR_MODE_AUTO,
            ],
            'forced' => [
                true,
                Configuration::COLOR_MODE_FORCED,
            ],
            'disabled' => [
                false,
                Configuration::COLOR_MODE_DISABLED,
            ],
        ];
    }

    /** @dataProvider getOutputDecoratedProvider */
    public function testGetOutputDecorated($expectation, $colorMode)
    {
        if ($colorMode === Configuration::COLOR_MODE_AUTO) {
            $this->markTestSkipped('This test won\'t work on CI without overriding pipe detection');
        }

        $config = $this->getConfig();
        $config->setColorMode($colorMode);

        $this->assertSame($expectation, $config->getOutputDecorated());
    }

    public function setColorModeValidProvider()
    {
        return [
            'auto'     => [Configuration::COLOR_MODE_AUTO],
            'forced'   => [Configuration::COLOR_MODE_FORCED],
            'disabled' => [Configuration::COLOR_MODE_DISABLED],
        ];
    }

    /** @dataProvider setColorModeValidProvider */
    public function testSetColorModeValid($colorMode)
    {
        $config = $this->getConfig();
        $config->setColorMode($colorMode);

        $this->assertSame($colorMode, $config->colorMode());
    }

    public function testSetColorModeInvalid()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid color mode: some invalid mode');

        $config = $this->getConfig();
        $config->setColorMode('some invalid mode');

        $this->fail();
    }

    public function getOutputVerbosityProvider()
    {
        return [
            'quiet'        => [OutputInterface::VERBOSITY_QUIET, Configuration::VERBOSITY_QUIET],
            'normal'       => [OutputInterface::VERBOSITY_NORMAL, Configuration::VERBOSITY_NORMAL],
            'verbose'      => [OutputInterface::VERBOSITY_VERBOSE, Configuration::VERBOSITY_VERBOSE],
            'very_verbose' => [OutputInterface::VERBOSITY_VERY_VERBOSE, Configuration::VERBOSITY_VERY_VERBOSE],
            'debug'        => [OutputInterface::VERBOSITY_DEBUG, Configuration::VERBOSITY_DEBUG],
        ];
    }

    /**
     * @dataProvider getOutputVerbosityProvider
     */
    public function testGetOutputVerbosity($expectation, $verbosity)
    {
        $config = $this->getConfig();
        $config->setVerbosity($verbosity);

        $this->assertSame($expectation, $config->getOutputVerbosity());
    }

    public function setVerbosityValidProvider()
    {
        return [
            'quiet'        => [Configuration::VERBOSITY_QUIET],
            'normal'       => [Configuration::VERBOSITY_NORMAL],
            'verbose'      => [Configuration::VERBOSITY_VERBOSE],
            'very_verbose' => [Configuration::VERBOSITY_VERY_VERBOSE],
            'debug'        => [Configuration::VERBOSITY_DEBUG],
        ];
    }

    /** @dataProvider setVerbosityValidProvider */
    public function testSetVerbosityValid($verbosity)
    {
        $config = $this->getConfig();
        $config->setVerbosity($verbosity);

        $this->assertSame($verbosity, $config->verbosity());
    }

    public function testSetVerbosityInvalid()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid verbosity level: some invalid verbosity');

        $config = $this->getConfig();
        $config->setVerbosity('some invalid verbosity');

        $this->fail();
    }

    public function getInputInteractiveProvider()
    {
        return [
            'auto' => [
                null,
                Configuration::INTERACTIVE_MODE_AUTO,
            ],
            'forced' => [
                true,
                Configuration::INTERACTIVE_MODE_FORCED,
            ],
            'disabled' => [
                false,
                Configuration::INTERACTIVE_MODE_DISABLED,
            ],
        ];
    }

    /** @dataProvider getInputInteractiveProvider */
    public function testGetInputInteractive($expectation, $interactive)
    {
        if ($interactive === Configuration::INTERACTIVE_MODE_AUTO) {
            $this->markTestSkipped('This test won\'t work on CI without overriding pipe detection');
        }

        $config = $this->getConfig();
        $config->setInteractiveMode($interactive);

        $this->assertSame($expectation, $config->getInputInteractive());
    }

    public function setInteractiveModeValidProvider()
    {
        return [
            'auto'     => [Configuration::INTERACTIVE_MODE_AUTO],
            'forced'   => [Configuration::INTERACTIVE_MODE_FORCED],
            'disabled' => [Configuration::INTERACTIVE_MODE_DISABLED],
        ];
    }

    /** @dataProvider setInteractiveModeValidProvider */
    public function testsetInteractiveModeValid($interactive)
    {
        $config = $this->getConfig();
        $config->setInteractiveMode($interactive);

        $this->assertSame($interactive, $config->interactiveMode());
    }

    public function testsetInteractiveModeInvalid()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid interactive mode: nope');

        $config = $this->getConfig();
        $config->setInteractiveMode('nope');

        $this->fail();
    }

    public function testSetCheckerValid()
    {
        $config = $this->getConfig();
        $checker = new GitHubChecker();

        $config->setChecker($checker);

        $this->assertSame($checker, $config->getChecker());
    }

    public function testUpdateChecksSkipUnusableCacheFiles()
    {
        $dir = TempPaths::directory('psysh-test-updates-');
        // Directories can be writable but can't be opened as cache files, even as root.
        \mkdir($dir.'/update_check.json');
        \mkdir($dir.'/manual_update_check.json');

        $config = $this->getConfig();
        $config->setConfigDir($dir);

        $this->assertInstanceOf(NoopChecker::class, $config->getChecker());
        $this->assertNull($config->getManualChecker());
    }

    public function testUpdateChecksCreateAndReuseCacheFiles()
    {
        $dir = TempPaths::reserve('psysh-test-updates-');
        $config = $this->getConfig();
        $config->setConfigDir($dir);

        $this->assertSame($dir.'/update_check.json', $config->getUpdateCheckCacheFile());
        $this->assertSame($dir.'/manual_update_check.json', $config->getManualUpdateCheckCacheFile());
        \file_put_contents($dir.'/update_check.json', \json_encode([
            'last_check' => \date(\DATE_ATOM),
            'release'    => ['tag_name' => 'v1.2.3'],
        ]));
        \file_put_contents($dir.'/manual_update_check.json', \json_encode([
            'last_check'     => \date(\DATE_ATOM),
            'latest_version' => '3.2.1',
        ]));

        $this->assertSame('v1.2.3', $config->getChecker()->getLatest());
        $this->assertSame('3.2.1', $config->getManualChecker()->getLatest());
    }

    public function testUnavailableCacheSkipsManualDiscovery()
    {
        $config = $this->getMockBuilder(Configuration::class)
            ->setConstructorArgs([['configDir' => TempPaths::file('psysh-test-updates-')]])
            ->onlyMethods(['getManualDbFile'])
            ->getMock();
        $config->expects($this->never())->method('getManualDbFile');

        $this->assertInstanceOf(NoopChecker::class, $config->getChecker());
        $this->assertNull($config->getManualChecker());
    }

    public function testForcedUpdateChecksDoNotRequireCacheFiles()
    {
        $config = $this->getConfig();
        $config->setConfigDir(TempPaths::file('psysh-test-updates-'));
        $config->setUpdateCheck('always');
        $config->setUpdateManualCheck('never');

        $this->assertInstanceOf(GitHubChecker::class, $config->getChecker());
        $this->assertInstanceOf(ManualUpdater\GitHubChecker::class, $config->getManualChecker(null, true));
    }

    public function testSetFormatterStyles()
    {
        $config = $this->getConfig();
        $config->setFormatterStyles([
            'mario' => ['white', 'red'],
            'luigi' => ['white', 'green'],
        ]);

        $formatter = $config->getOutput()->getFormatter();

        $this->assertTrue($formatter->hasStyle('mario'));
        $this->assertTrue($formatter->hasStyle('luigi'));

        $mario = $formatter->getStyle('mario');
        $this->assertSame("\e[37;41mwheee\e[39;49m", $mario->apply('wheee'));

        $luigi = $formatter->getStyle('luigi');
        $this->assertSame("\e[37;42mwheee\e[39;49m", $luigi->apply('wheee'));
    }

    public function testSetFormatterStylesRuntimeUpdates()
    {
        $config = $this->getConfig();
        $formatter = $config->getOutput()->getFormatter();

        $this->assertFalse($formatter->hasStyle('mario'));
        $this->assertFalse($formatter->hasStyle('luigi'));

        $config->setFormatterStyles([
            'mario' => ['white', 'red'],
            'luigi' => ['white', 'green'],
        ]);

        $this->assertTrue($formatter->hasStyle('mario'));
        $this->assertTrue($formatter->hasStyle('luigi'));

        $mario = $formatter->getStyle('mario');
        $this->assertSame("\e[37;41mwheee\e[39;49m", $mario->apply('wheee'));

        $luigi = $formatter->getStyle('luigi');
        $this->assertSame("\e[37;42mwheee\e[39;49m", $luigi->apply('wheee'));

        $config->setFormatterStyles([
            'mario' => ['red', 'white'],
            'luigi' => ['green', 'white'],
        ]);

        $mario = $formatter->getStyle('mario');
        $this->assertSame("\e[31;47mwheee\e[39;49m", $mario->apply('wheee'));

        $luigi = $formatter->getStyle('luigi');
        $this->assertSame("\e[32;47mwheee\e[39;49m", $luigi->apply('wheee'));
    }

    /**
     * @dataProvider invalidStyles
     */
    public function testSetFormatterStylesInvalid($styles, $option)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid');
        $this->expectExceptionMessage($option);

        $config = $this->getConfig();
        $config->setFormatterStyles($styles);

        $this->fail();
    }

    public function invalidStyles()
    {
        return [
            [
                ['error' => ['burgundy', null, ['bold']]],
                '"burgundy"',
            ],
            [
                ['error' => ['red', 'ink', ['bold']]],
                '"ink"',
            ],
            [
                ['error' => ['black', 'red', ['marquee']]],
                '"marquee"',
            ],
        ];
    }

    /**
     * @dataProvider inputStrings
     */
    public function testConfigurationFromInput($inputString, $verbosity, $colorMode, $interactiveMode, $rawOutput, $yolo)
    {
        $input = $this->getBoundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($verbosity, $config->verbosity());
        $this->assertSame($colorMode, $config->colorMode());
        $this->assertSame($interactiveMode, $config->interactiveMode());
        $this->assertSame($rawOutput, $config->rawOutput());
        $this->assertSame($yolo, $config->yolo());

        $input = $this->getUnboundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($verbosity, $config->verbosity());
        $this->assertSame($colorMode, $config->colorMode());
        $this->assertSame($interactiveMode, $config->interactiveMode());
        $this->assertSame($rawOutput, $config->rawOutput());
        $this->assertSame($yolo, $config->yolo());
    }

    public function inputStrings()
    {
        return [
            ['', Configuration::VERBOSITY_NORMAL, Configuration::COLOR_MODE_AUTO, Configuration::INTERACTIVE_MODE_AUTO, false, false],
            ['--raw-output --color --interactive --verbose', Configuration::VERBOSITY_VERBOSE, Configuration::COLOR_MODE_FORCED, Configuration::INTERACTIVE_MODE_FORCED, false, false],
            ['--raw-output --no-color --no-interactive --quiet', Configuration::VERBOSITY_QUIET, Configuration::COLOR_MODE_DISABLED, Configuration::INTERACTIVE_MODE_DISABLED, true, false],
            ['--quiet --color --interactive', Configuration::VERBOSITY_QUIET, Configuration::COLOR_MODE_FORCED, Configuration::INTERACTIVE_MODE_FORCED, false, false],
            ['--quiet --yolo', Configuration::VERBOSITY_QUIET, Configuration::COLOR_MODE_AUTO, Configuration::INTERACTIVE_MODE_AUTO, false, true],
        ];
    }

    public function testConfigurationFromInputSpecificity()
    {
        $input = $this->getBoundStringInput('--raw-output --color --interactive --verbose');
        $config = Configuration::fromInput($input);
        $this->assertSame(Configuration::VERBOSITY_VERBOSE, $config->verbosity());
        $this->assertSame(Configuration::COLOR_MODE_FORCED, $config->colorMode());
        $this->assertSame(Configuration::INTERACTIVE_MODE_FORCED, $config->interactiveMode());
        $this->assertFalse($config->rawOutput(), '--raw-output is ignored with interactive input');

        $input = $this->getBoundStringInput('--verbose --quiet --color --no-color --interactive --no-interactive');
        $config = Configuration::fromInput($input);
        $this->assertSame(Configuration::VERBOSITY_QUIET, $config->verbosity(), '--quiet trumps --verbose');
        $this->assertSame(Configuration::COLOR_MODE_FORCED, $config->colorMode(), '--color trumps --no-color');
        $this->assertSame(Configuration::INTERACTIVE_MODE_FORCED, $config->interactiveMode(), '--interactive trumps --no-interactive');
    }

    /**
     * @dataProvider verbosityInputStrings
     */
    public function testConfigurationFromInputVerbosityLevels($inputString, $verbosity)
    {
        $input = $this->getBoundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($verbosity, $config->verbosity());

        $input = $this->getUnboundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($verbosity, $config->verbosity());
    }

    public function verbosityInputStrings()
    {
        return [
            ['--verbose 0',  Configuration::VERBOSITY_NORMAL],
            ['--verbose=0',  Configuration::VERBOSITY_NORMAL],
            ['--verbose 1',  Configuration::VERBOSITY_VERBOSE],
            ['--verbose=1',  Configuration::VERBOSITY_VERBOSE],
            ['-v',           Configuration::VERBOSITY_VERBOSE],
            ['--verbose 2',  Configuration::VERBOSITY_VERY_VERBOSE],
            ['--verbose=2',  Configuration::VERBOSITY_VERY_VERBOSE],
            ['-vv',          Configuration::VERBOSITY_VERY_VERBOSE],
            ['--verbose 3',  Configuration::VERBOSITY_DEBUG],
            ['--verbose=3',  Configuration::VERBOSITY_DEBUG],
            ['-vvv',         Configuration::VERBOSITY_DEBUG],
            // no `--verbose -1` because that's not a valid option value :P
            ['--verbose=-1', Configuration::VERBOSITY_QUIET],
            ['--quiet', Configuration::VERBOSITY_QUIET],
        ];
    }

    /**
     * @dataProvider shortInputStrings
     */
    public function testConfigurationFromInputShortOptions($inputString, $verbosity, $interactiveMode, $rawOutput, $skipUnbound = false)
    {
        $input = $this->getBoundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($verbosity, $config->verbosity());
        $this->assertSame($interactiveMode, $config->interactiveMode());
        $this->assertSame($rawOutput, $config->rawOutput());

        if ($skipUnbound) {
            $this->markTestSkipped($inputString.' fails with unbound input');
        }

        $input = $this->getUnboundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($verbosity, $config->verbosity());
        $this->assertSame($interactiveMode, $config->interactiveMode());
        $this->assertSame($rawOutput, $config->rawOutput());
    }

    public function shortInputStrings()
    {
        return [
            // Can't do `-nrq`-style compact short options with unbound input.
            ['-nrq',     Configuration::VERBOSITY_QUIET,        Configuration::INTERACTIVE_MODE_DISABLED, true, true],
            ['-n -r -q', Configuration::VERBOSITY_QUIET,        Configuration::INTERACTIVE_MODE_DISABLED, true],
            ['-v',       Configuration::VERBOSITY_VERBOSE,      Configuration::INTERACTIVE_MODE_AUTO,     false],
            ['-vv',      Configuration::VERBOSITY_VERY_VERBOSE, Configuration::INTERACTIVE_MODE_AUTO,     false],
            ['-vvv',     Configuration::VERBOSITY_DEBUG,        Configuration::INTERACTIVE_MODE_AUTO,     false],
        ];
    }

    public function testConfigurationFromInputAliases()
    {
        $input = $this->getBoundStringInput('--ansi --interaction');
        $config = Configuration::fromInput($input);
        $this->assertSame(Configuration::COLOR_MODE_FORCED, $config->colorMode());
        $this->assertSame(Configuration::INTERACTIVE_MODE_FORCED, $config->interactiveMode());

        $input = $this->getBoundStringInput('--no-ansi --no-interaction');
        $config = Configuration::fromInput($input);
        $this->assertSame(Configuration::COLOR_MODE_DISABLED, $config->colorMode());
        $this->assertSame(Configuration::INTERACTIVE_MODE_DISABLED, $config->interactiveMode());
    }

    /**
     * @dataProvider pagerInputStrings
     */
    public function testConfigurationFromInputPager($inputString, $expectedPager)
    {
        $input = $this->getBoundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($expectedPager, $config->getPager());

        $input = $this->getUnboundStringInput($inputString);
        $config = Configuration::fromInput($input);
        $this->assertSame($expectedPager, $config->getPager());
    }

    public function pagerInputStrings()
    {
        return [
            ['--pager=less', 'less'],
            ['--pager=more', 'more'],
            ['--no-pager', false],
        ];
    }

    public function testConfigurationFromInputPagerSpecificity()
    {
        $input = $this->getBoundStringInput('--pager=more --no-pager');
        $config = Configuration::fromInput($input);
        $this->assertSame('more', $config->getPager(), '--pager trumps --no-pager');

        $input = $this->getUnboundStringInput('--pager=more --no-pager');
        $config = Configuration::fromInput($input);
        $this->assertSame('more', $config->getPager(), '--pager trumps --no-pager (unbound)');
    }

    public function testConfigurationFromInputPagerOverridesConfig()
    {
        $configFile = __DIR__.'/Fixtures/config-with-pager.php';

        $input = $this->getBoundStringInput('--pager=less', $configFile);
        $config = Configuration::fromInput($input);
        $this->assertSame('less', $config->getPager());

        $input = $this->getBoundStringInput('--pager', $configFile);
        $config = Configuration::fromInput($input);
        $this->assertNull($config->getPager());

        $input = $this->getBoundStringInput('--no-pager', $configFile);
        $config = Configuration::fromInput($input);
        $this->assertFalse($config->getPager());
    }

    public function testConfigurationFromInputBarePagerUsesDefaultResolution()
    {
        $configFile = __DIR__.'/Fixtures/config-with-pager.php';

        $input = $this->getBoundStringInput('--pager', $configFile);
        $config = Configuration::fromInput($input);
        $this->assertNull($config->getPager());

        $input = $this->getUnboundStringInput('--pager', $configFile);
        $config = Configuration::fromInput($input);
        $this->assertNull($config->getPager());
    }

    public function testSetPagerAcceptsTrueForUserlandPager()
    {
        $config = new Configuration(['configFile' => __DIR__.'/Fixtures/empty.php']);
        $config->setPager(true);

        $this->assertTrue($config->getPager());
    }

    public function testExperimentalReadlinePagerFallsBackWhenInputIsNotInteractive()
    {
        $config = new Configuration(['configFile' => __DIR__.'/Fixtures/empty.php']);
        $config->setUseExperimentalReadline(true);
        $config->setInteractiveMode(Configuration::INTERACTIVE_MODE_DISABLED);
        $config->setUsePcntl(false);

        $this->assertNull($config->getPager());
    }

    public function testSetPagerRejectsUnexpectedValues()
    {
        $config = new Configuration(['configFile' => __DIR__.'/Fixtures/empty.php']);

        $this->expectException(\InvalidArgumentException::class);
        $config->setPager(42);
    }

    public function testConfigurationFromInputBarePagerOverridesHomeAndLocalConfig()
    {
        $oldPwd = \getcwd();
        $oldHome = $_SERVER['HOME'] ?? null;
        $oldXdgConfigHome = $_SERVER['XDG_CONFIG_HOME'] ?? null;
        $oldXdgConfigDirs = $_SERVER['XDG_CONFIG_DIRS'] ?? null;

        $root = TempPaths::directory('psysh-test-config-');
        $projectDir = $root.'/project';
        $xdgConfigHome = $root.'/xdg-config';
        $xdgConfigDirs = $root.'/xdg-config-dirs';
        $homeConfigFile = $xdgConfigHome.'/psysh/config.php';
        $localConfigFile = $projectDir.'/.psysh.php';

        @\mkdir($projectDir, 0700, true);
        @\mkdir($xdgConfigHome.'/psysh', 0700, true);
        @\mkdir($xdgConfigDirs, 0700, true);

        \file_put_contents($homeConfigFile, <<<'PHP'
<?php

return [
    'pager' => 'more',
];
PHP
        );

        \file_put_contents($localConfigFile, <<<'PHP'
<?php

return [
    'pager' => 'most',
    'usePcntl' => false,
];
PHP
        );

        try {
            $_SERVER['HOME'] = $root.'/home';
            $_SERVER['XDG_CONFIG_HOME'] = $xdgConfigHome;
            $_SERVER['XDG_CONFIG_DIRS'] = $xdgConfigDirs;
            \chdir($projectDir);

            $input = $this->getStringInput('--trust-project');
            $config = Configuration::fromInput($input);
            $this->assertSame('most', $config->getPager());

            $input = $this->getStringInput('--pager --trust-project');
            $config = Configuration::fromInput($input);
            $this->assertNull($config->getPager());
        } finally {
            \chdir($oldPwd);

            if ($oldHome !== null) {
                $_SERVER['HOME'] = $oldHome;
            } else {
                unset($_SERVER['HOME']);
            }

            if ($oldXdgConfigHome !== null) {
                $_SERVER['XDG_CONFIG_HOME'] = $oldXdgConfigHome;
            } else {
                unset($_SERVER['XDG_CONFIG_HOME']);
            }

            if ($oldXdgConfigDirs !== null) {
                $_SERVER['XDG_CONFIG_DIRS'] = $oldXdgConfigDirs;
            } else {
                unset($_SERVER['XDG_CONFIG_DIRS']);
            }
        }
    }

    public function testConfigurationFromInputWithWrapperPagerOptionDefaultingToNull()
    {
        $configFile = __DIR__.'/Fixtures/config-with-pager.php';
        $input = new StringInput('--config '.\escapeshellarg($configFile));
        $input->bind(new InputDefinition([
            new InputOption('config', 'c', InputOption::VALUE_REQUIRED),
            new InputOption('pager', null, InputOption::VALUE_OPTIONAL),
        ]));

        $config = Configuration::fromInput($input);
        $this->assertSame('more', $config->getPager());
    }

    public function testConfigurationFromInputWithWrapperPagerFlagUsesDefaultResolution()
    {
        $input = new StringInput('--pager --config '.\escapeshellarg(__DIR__.'/Fixtures/config-with-pager.php'));
        $input->bind(new InputDefinition([
            new InputOption('config', 'c', InputOption::VALUE_REQUIRED),
            new InputOption('pager', null, InputOption::VALUE_NONE),
        ]));

        $config = Configuration::fromInput($input);
        $this->assertNull($config->getPager());
    }

    public function testConfigurationFromInputWarmAutoload()
    {
        // Test without --warm-autoload flag (default is no warmers)
        $input = $this->getBoundStringInput('');
        $config = Configuration::fromInput($input);
        $this->assertCount(0, $config->getAutoloadWarmers());

        // Test with --warm-autoload flag in a trusted project
        $input = $this->getBoundStringInput('--warm-autoload --trust-project');
        $config = Configuration::fromInput($input);
        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(1, $warmers);
        $this->assertInstanceOf('Psy\TabCompletion\AutoloadWarmer\ComposerAutoloadWarmer', $warmers[0]);
    }

    public function testConfigurationFromInputWarmAutoloadRequiresTrust()
    {
        $input = $this->getBoundStringInput('--warm-autoload');
        $config = Configuration::fromInput($input);
        $errorOutput = $this->captureErrorOutput($config);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(0, $warmers);
        $this->assertStringContainsString('Skipping project autoload', $errorOutput->fetch());
    }

    public function testConfigurationFromInputExperimentalReadline()
    {
        // Test without --experimental-readline flag (default is false)
        $input = $this->getBoundStringInput('');
        $config = Configuration::fromInput($input);
        $this->assertFalse($config->useExperimentalReadline());

        // Test with --experimental-readline flag
        $input = $this->getBoundStringInput('--experimental-readline');
        $config = Configuration::fromInput($input);
        $this->assertTrue($config->useExperimentalReadline());
    }

    public function testExperimentalReadlineOption()
    {
        // Test default value
        $config = $this->getConfig();
        $this->assertFalse($config->useExperimentalReadline());

        // Test setter
        $config->setUseExperimentalReadline(true);
        $this->assertTrue($config->useExperimentalReadline());

        // Test via config array
        $config = new Configuration([
            'configFile'              => __DIR__.'/Fixtures/empty.php',
            'useExperimentalReadline' => true,
        ]);
        $this->assertTrue($config->useExperimentalReadline());

        $config = new Configuration([
            'configFile'              => __DIR__.'/Fixtures/empty.php',
            'useExperimentalReadline' => false,
        ]);
        $this->assertFalse($config->useExperimentalReadline());
    }

    public function testInteractiveSyntaxHighlightingOption()
    {
        $config = $this->getConfig();
        $this->assertTrue($config->useSyntaxHighlighting());

        $config->setUseSyntaxHighlighting(false);
        $this->assertFalse($config->useSyntaxHighlighting());

        $config = new Configuration([
            'configFile'            => __DIR__.'/Fixtures/empty.php',
            'useSyntaxHighlighting' => false,
        ]);
        $this->assertFalse($config->useSyntaxHighlighting());

        $config = new Configuration([
            'configFile'            => __DIR__.'/Fixtures/empty.php',
            'useSyntaxHighlighting' => true,
        ]);
        $this->assertTrue($config->useSyntaxHighlighting());
    }

    public function testHistoryFileUsesLegacyPathForStandardReadline()
    {
        $dir = TempPaths::directory('psysh-test-config-history-');

        $legacyHistoryFile = $dir.'/history';
        \file_put_contents($legacyHistoryFile, "echo 1\n");

        $config = new Configuration([
            'configFile' => __DIR__.'/Fixtures/empty.php',
            'configDir'  => $dir,
        ]);

        $this->assertSame($legacyHistoryFile, $config->getHistoryFile());
    }

    public function testInteractiveHistoryBootstrapsFromLegacyThenDiverges()
    {
        $dir = TempPaths::directory('psysh-test-config-history-');

        $legacyHistoryFile = $dir.'/history';
        \file_put_contents($legacyHistoryFile, "legacy one\nlegacy two\n");

        $config = new Configuration([
            'configFile' => __DIR__.'/Fixtures/empty.php',
            'configDir'  => $dir,
        ]);
        $config->setReadline(new InteractiveReadline(false));

        $jsonlHistoryFile = $config->getHistoryFile();
        $this->assertSame($dir.'/psysh_history.jsonl', $jsonlHistoryFile);
        $this->assertFileExists($jsonlHistoryFile);

        $history = new History();
        $history->loadFromFile($jsonlHistoryFile);
        $commands = \array_map(fn ($entry) => $entry['command'], $history->getAll());
        $this->assertSame(['legacy one', 'legacy two'], $commands);

        // Once JSONL exists, it should no longer track legacy history updates.
        \file_put_contents($legacyHistoryFile, "legacy one\nlegacy two\nlegacy three\n");

        $config2 = new Configuration([
            'configFile' => __DIR__.'/Fixtures/empty.php',
            'configDir'  => $dir,
        ]);
        $config2->setReadline(new InteractiveReadline(false));
        $this->assertSame($jsonlHistoryFile, $config2->getHistoryFile());

        $history2 = new History();
        $history2->loadFromFile($jsonlHistoryFile);
        $commands2 = \array_map(fn ($entry) => $entry['command'], $history2->getAll());
        $this->assertSame(['legacy one', 'legacy two'], $commands2);
    }

    private function getBoundStringInput($string, $configFile = null)
    {
        $input = $this->getUnboundStringInput($string, $configFile);
        $input->bind(new InputDefinition(Configuration::getInputOptions()));

        return $input;
    }

    private function getUnboundStringInput($string, $configFile = null)
    {
        if ($configFile === null) {
            $configFile = __DIR__.'/Fixtures/empty.php';
        }

        return new StringInput($string.' --config '.\escapeshellarg($configFile));
    }

    private function getStringInput(string $string, bool $bind = true): StringInput
    {
        $input = new StringInput($string);

        if ($bind) {
            $input->bind(new InputDefinition(Configuration::getInputOptions()));
        }

        return $input;
    }

    public function testRewriteBackticksOption()
    {
        $config = $this->getConfig();
        $config->loadConfig(['rewriteBackticks' => true, 'yolo' => true]);
        $this->assertSame('return \\shell_exec("pwd");', $config->getCodeCleaner()->clean(['`pwd`']));

        $config = $this->getConfig();
        $config->loadConfig(['rewriteBackticks' => false]);
        $this->assertSame('return `pwd`;', $config->getCodeCleaner()->clean(['`pwd`']));
    }

    public function testYoloMode()
    {
        $config = $this->getConfig();
        $this->assertFalse($config->yolo());

        $config->setYolo(true);
        $this->assertTrue($config->yolo());

        // The CodeCleaner will not be updated after the first time we access it:
        $this->assertTrue($config->getCodeCleaner()->yolo());
    }

    public function testWarmAutoloadDefault()
    {
        $config = $this->getConfig();
        $warmers = $config->getAutoloadWarmers();

        // Default is disabled (opt-in)
        $this->assertSame([], $warmers);
    }

    public function testWarmAutoloadDisabled()
    {
        $config = $this->getConfig();
        $config->setWarmAutoload(false);

        $this->assertSame([], $config->getAutoloadWarmers());
    }

    public function testWarmAutoloadEnabled()
    {
        $config = $this->getConfig();
        $config->setTrustProject(true);
        $config->setWarmAutoload(true);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(1, $warmers);
        $this->assertInstanceOf('Psy\TabCompletion\AutoloadWarmer\ComposerAutoloadWarmer', $warmers[0]);
    }

    public function testWarmAutoloadWithEmptyArray()
    {
        $config = $this->getConfig();
        $config->setWarmAutoload([]);

        // Empty array = disabled (no actual config provided)
        $this->assertSame([], $config->getAutoloadWarmers());
    }

    public function testWarmAutoloadWithComposerConfig()
    {
        $config = $this->getConfig();
        $config->setTrustProject(true);
        $config->setWarmAutoload([
            'includeVendor'     => true,
            'excludeNamespaces' => ['App\\Legacy\\'],
        ]);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(1, $warmers);
        $this->assertInstanceOf('Psy\TabCompletion\AutoloadWarmer\ComposerAutoloadWarmer', $warmers[0]);
    }

    public function testWarmAutoloadWithCustomWarmers()
    {
        $config = $this->getConfig();
        $customWarmer = $this->getMockBuilder('Psy\TabCompletion\AutoloadWarmer\AutoloadWarmerInterface')->getMock();

        $config->setWarmAutoload([
            'warmers' => [$customWarmer],
        ]);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(1, $warmers);
        $this->assertSame($customWarmer, $warmers[0]);
    }

    public function testWarmAutoloadWithCustomWarmersAndComposerConfig()
    {
        $config = $this->getConfig();
        $config->setTrustProject(true);
        $customWarmer = $this->getMockBuilder('Psy\TabCompletion\AutoloadWarmer\AutoloadWarmerInterface')->getMock();

        $config->setWarmAutoload([
            'warmers'       => [$customWarmer],
            'includeVendor' => true,
        ]);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(2, $warmers);
        $this->assertSame($customWarmer, $warmers[0]);
        $this->assertInstanceOf('Psy\TabCompletion\AutoloadWarmer\ComposerAutoloadWarmer', $warmers[1]);
    }

    public function testWarmAutoloadInvalidType()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('warmAutoload must be a boolean or configuration array');

        $config = $this->getConfig();
        $config->setWarmAutoload('invalid');
    }

    public function testWarmAutoloadInvalidWarmersType()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('warmAutoload[\'warmers\'] must be an array');

        $config = $this->getConfig();
        $config->setWarmAutoload([
            'warmers' => 'not an array',
        ]);
        $config->getAutoloadWarmers();
    }

    public function testWarmAutoloadInvalidWarmerInstance()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Autoload warmers must implement AutoloadWarmerInterface');

        $config = $this->getConfig();
        $config->setWarmAutoload([
            'warmers' => [new \stdClass()],
        ]);
        $config->getAutoloadWarmers();
    }

    // Trust/Restricted Mode Tests

    public function testTrustProjectModeDefaults()
    {
        $config = $this->getConfig();
        $this->assertSame(Configuration::PROJECT_TRUST_PROMPT, $config->getProjectTrustMode());
    }

    public function testSetTrustProjectWithBooleanTrue()
    {
        $config = $this->getConfig();
        $config->setTrustProject(true);
        $this->assertSame(Configuration::PROJECT_TRUST_ALWAYS, $config->getProjectTrustMode());
    }

    public function testSetTrustProjectWithBooleanFalse()
    {
        $config = $this->getConfig();
        $config->setTrustProject(false);
        $this->assertSame(Configuration::PROJECT_TRUST_NEVER, $config->getProjectTrustMode());
    }

    public function testSetTrustProjectWithNull()
    {
        $config = $this->getConfig();
        $config->setTrustProject(true);
        $config->setTrustProject(null);
        $this->assertSame(Configuration::PROJECT_TRUST_PROMPT, $config->getProjectTrustMode());
    }

    /**
     * @dataProvider trustProjectStringProvider
     */
    public function testSetTrustProjectWithString($input, $expected)
    {
        $config = $this->getConfig();
        $config->setTrustProject($input);
        $this->assertSame($expected, $config->getProjectTrustMode());
    }

    public function trustProjectStringProvider()
    {
        return [
            ['prompt', Configuration::PROJECT_TRUST_PROMPT],
            ['always', Configuration::PROJECT_TRUST_ALWAYS],
            ['never', Configuration::PROJECT_TRUST_NEVER],
            ['PROMPT', Configuration::PROJECT_TRUST_PROMPT],
            ['ALWAYS', Configuration::PROJECT_TRUST_ALWAYS],
            ['NEVER', Configuration::PROJECT_TRUST_NEVER],
            ['  prompt  ', Configuration::PROJECT_TRUST_PROMPT],
        ];
    }

    public function testSetTrustProjectInvalid()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid trustProject value');

        $config = $this->getConfig();
        $config->setTrustProject('invalid');
    }

    public function testConfigurationFromInputTrustProject()
    {
        $input = $this->getBoundStringInput('--trust-project');
        $config = Configuration::fromInput($input);
        $config->setWarmAutoload(true);

        // --trust-project allows ComposerAutoloadWarmer for this run
        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(1, $warmers, '--trust-project should allow ComposerAutoloadWarmer');
    }

    public function testConfigurationFromInputNoTrustProject()
    {
        $input = $this->getBoundStringInput('--no-trust-project');
        $config = Configuration::fromInput($input);
        $config->setWarmAutoload(true);
        $errorOutput = $this->captureErrorOutput($config);

        // --no-trust-project blocks ComposerAutoloadWarmer for this run
        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(0, $warmers, '--no-trust-project should block ComposerAutoloadWarmer');
        $this->assertStringContainsString('Skipping project autoload', $errorOutput->fetch());
    }

    public function testAutoloadWarmersFilteredWhenUntrusted()
    {
        $config = $this->getConfig();
        $config->setTrustProject(false);
        $config->setWarmAutoload(true);
        $errorOutput = $this->captureErrorOutput($config);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(0, $warmers, 'ComposerAutoloadWarmer should be filtered when project is untrusted');
        $this->assertStringContainsString('Skipping project autoload', $errorOutput->fetch());
    }

    public function testAutoloadWarmersNotFilteredWhenTrusted()
    {
        $config = $this->getConfig();
        $config->setTrustProject(true);
        $config->setWarmAutoload(true);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(1, $warmers);
        $this->assertInstanceOf('Psy\TabCompletion\AutoloadWarmer\ComposerAutoloadWarmer', $warmers[0]);
    }

    public function testCustomWarmersNotFilteredWhenUntrusted()
    {
        $config = $this->getConfig();
        $config->setTrustProject(false);
        $customWarmer = $this->getMockBuilder('Psy\TabCompletion\AutoloadWarmer\AutoloadWarmerInterface')->getMock();

        $config->setWarmAutoload([
            'warmers' => [$customWarmer],
        ]);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(1, $warmers);
        $this->assertSame($customWarmer, $warmers[0]);
    }

    public function testForceWarmAutoloadStillRespectsTrust()
    {
        $config = $this->getConfig();
        $config->setTrustProject(false);
        $config->setWarmAutoload(true);
        $config->setForceWarmAutoload(true);
        $errorOutput = $this->captureErrorOutput($config);

        $warmers = $config->getAutoloadWarmers();
        $this->assertCount(0, $warmers);
        $this->assertStringContainsString('Skipping project autoload', $errorOutput->fetch());
    }

    public function testUseTabCompletionWithInteractiveReadline()
    {
        $config = $this->getConfig();
        $config->setReadline(new InteractiveReadline(false));

        // Defaults to true with InteractiveReadlineInterface
        $this->assertTrue($config->useTabCompletion());
    }

    public function testUseTabCompletionDisabledWithInteractiveReadline()
    {
        $config = new Configuration([
            'configFile'       => __DIR__.'/Fixtures/empty.php',
            'useTabCompletion' => false,
        ]);
        $config->setReadline(new InteractiveReadline(false));

        // Respects explicit false even with InteractiveReadlineInterface
        $this->assertFalse($config->useTabCompletion());
    }
}
