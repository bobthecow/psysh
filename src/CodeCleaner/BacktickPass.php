<?php

/*
 * This file is part of Psy Shell.
 *
 * (c) 2012-2026 Justin Hileman
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Psy\CodeCleaner;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Encapsed;

/**
 * Rewrite the backtick operator deprecated in PHP 8.5.
 */
class BacktickPass extends CodeCleanerPass
{
    public function leaveNode(Node $node): ?FuncCall
    {
        if (!$node instanceof ShellExec) {
            return null;
        }

        // Probing for InterpolatedString can load it from a second autoloader alongside PHP-Parser 4.
        // @phan-suppress-next-line PhanDeprecatedClass Encapsed is native in 4.x and an alias in 5.x.
        $command = new Encapsed($node->parts);

        return new FuncCall(new FullyQualified('shell_exec'), [new Arg($command)], $node->getAttributes());
    }
}
