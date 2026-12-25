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
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use Psy\Exception\ParseErrorException;

/**
 * Validate that the list assignment.
 */
class ListPass extends CodeCleanerPass
{
    /**
     * Validate use of list assignment.
     *
     * @throws ParseErrorException if the user used empty with anything but a variable
     *
     * @param Node $node
     *
     * @return int|Node|null Replacement node (or special return value)
     */
    public function enterNode(Node $node)
    {
        if (!$node instanceof Assign) {
            return null;
        }

        $pattern = $node->var;
        if (!$pattern instanceof Array_ && !$pattern instanceof List_) {
            return null;
        }

        self::validatePattern($pattern);

        if (self::hasReference($pattern) && !self::isWritable($node->expr)) {
            throw self::parseError('Cannot assign reference to non referenceable value', $node->expr);
        }

        return null;
    }

    /**
     * Recursively validate a destructuring pattern.
     *
     * @throws ParseErrorException if PHP would refuse to compile the pattern
     *
     * @param Array_|List_ $pattern
     */
    private static function validatePattern(Node $pattern): void
    {
        if ($pattern instanceof Array_ && $pattern->getAttribute('kind') === Array_::KIND_LONG) {
            throw self::parseError('Cannot assign to array(), use [] instead', $pattern);
        }

        $items = $pattern->items;
        $isShort = self::isShortSyntax($pattern);

        // PHP-Parser keeps the trailing comma of `list($a,)` as an empty item, but drops it for `[$a,]`.
        if (!$isShort && $items !== [] && \end($items) === null) {
            \array_pop($items);
        }

        $isKeyed = null;
        foreach ($items as $item) {
            if ($item !== null) {
                $isKeyed = $item->key !== null;
                break;
            }
        }

        if ($isKeyed === null) {
            throw self::parseError('Cannot use empty list', $pattern);
        }

        foreach ($items as $item) {
            if ($item === null) {
                if ($isKeyed) {
                    throw self::parseError('Cannot use empty array entries in keyed array assignment', $pattern);
                }

                continue;
            }

            if (!empty($item->unpack)) {
                throw self::parseError('Spread operator is not supported in assignments', $item);
            }

            if (($item->key !== null) !== $isKeyed) {
                throw self::parseError('Cannot mix keyed and unkeyed array entries in assignments', $item);
            }

            $value = $item->value;
            if ($value instanceof Array_ || $value instanceof List_) {
                if (self::isShortSyntax($value) !== $isShort) {
                    throw self::parseError('Cannot mix [] and list()', $value);
                }

                self::validatePattern($value);
            } elseif ($value instanceof Variable && $value->name === 'this') {
                throw self::parseError('Cannot re-assign $this', $value);
            } elseif (\PHP_VERSION_ID >= 80100 && $value instanceof Variable && $value->name === 'GLOBALS') {
                throw self::parseError('$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax', $value);
            } elseif (self::isCall($value) || !self::isWritable($value)) {
                throw self::parseError('Assignments can only happen to writable values', $item);
            }
        }
    }

    /**
     * Check whether a (valid) destructuring pattern assigns anything by reference.
     *
     * @param Array_|List_ $pattern
     */
    private static function hasReference(Node $pattern): bool
    {
        foreach ($pattern->items as $item) {
            if ($item === null) {
                continue;
            }

            $value = $item->value;
            if ($item->byRef || (($value instanceof Array_ || $value instanceof List_) && self::hasReference($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a pattern is written as `[]` rather than `list()`.
     *
     * PHP-Parser 4.x uses Array_ for the short syntax, 5.x uses List_ with a `kind` attribute.
     */
    private static function isShortSyntax(Node $pattern): bool
    {
        return $pattern instanceof Array_ || $pattern->getAttribute('kind') === Array_::KIND_SHORT;
    }

    private static function parseError(string $message, Node $node): ParseErrorException
    {
        return new ParseErrorException($message, ['startLine' => $node->getStartLine(), 'endLine' => $node->getEndLine()]);
    }

    /**
     * Check whether a value can be written to, or referenced.
     */
    private static function isWritable(Node $value): bool
    {
        $viaProperty = false;
        while ($value instanceof ArrayDimFetch || $value instanceof PropertyFetch) {
            $viaProperty = $viaProperty || $value instanceof PropertyFetch;
            $value = $value->var;
        }

        // PHP 8.6 permits writes through properties of objects held in constants.
        if (\PHP_VERSION_ID >= 80600 && $viaProperty && ($value instanceof ConstFetch || $value instanceof ClassConstFetch)) {
            return true;
        }

        // We just kind of give up if it's a method call. We can't tell if it's
        // valid via static analysis.
        return $value instanceof Variable || $value instanceof StaticPropertyFetch || self::isCall($value);
    }

    private static function isCall(Node $value): bool
    {
        return $value instanceof FuncCall ||
            $value instanceof MethodCall ||
            $value instanceof StaticCall ||
            $value instanceof Pipe; // PHP 8.5+
    }
}
