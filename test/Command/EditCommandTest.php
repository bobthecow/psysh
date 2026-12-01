<?php

/*
 * This file is part of Psy Shell.
 *
 * (c) 2012-2026 Justin Hileman
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Psy\Test\Command;

use Psy\Command\EditCommand;
use Psy\Shell;
use Psy\Test\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class EditCommandTest extends TestCase
{
    /**
     * @requires function pcntl_signal
     * @requires function pcntl_signal_get_handler
     */
    public function testEditPreservesTheInterruptHandler()
    {
        $originalEditor = $_SERVER['EDITOR'] ?? null;
        $originalHandler = \pcntl_signal_get_handler(\SIGINT);
        $handler = static function (): void {
        };

        try {
            $_SERVER['EDITOR'] = 'true';
            \pcntl_signal(\SIGINT, $handler);

            $command = new EditCommand(\sys_get_temp_dir());
            $command->setApplication(new Shell());
            $tester = new CommandTester($command);
            $tester->execute(['file' => __FILE__]);

            $this->assertSame($handler, \pcntl_signal_get_handler(\SIGINT));
        } finally {
            \pcntl_signal(\SIGINT, $originalHandler);
            if ($originalEditor === null) {
                unset($_SERVER['EDITOR']);
            } else {
                $_SERVER['EDITOR'] = $originalEditor;
            }
        }
    }
}
