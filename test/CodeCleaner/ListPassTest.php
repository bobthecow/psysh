<?php

/*
 * This file is part of Psy Shell.
 *
 * (c) 2012-2026 Justin Hileman
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Psy\Test\CodeCleaner;

use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\FuncCall;
use Psy\CodeCleaner;
use Psy\CodeCleaner\ListPass;
use Psy\Exception\ParseErrorException;

class ListPassTest extends CodeCleanerTestCase
{
    /**
     * @before
     */
    public function getReady()
    {
        $this->setPass(new ListPass());
    }

    /**
     * @dataProvider invalidStatements
     */
    public function testProcessInvalidStatement($code, $expectedMessage)
    {
        $this->expectException(ParseErrorException::class);
        $this->expectExceptionMessage($expectedMessage);

        $stmts = $this->parse($code);
        $this->traverser->traverse($stmts);

        $this->fail();
    }

    public function invalidStatements()
    {
        $errorEmptyList = 'Cannot use empty list';
        $errorNonVariableAssign = 'Assignments can only happen to writable values';
        $errorPhpParserSyntax = 'PHP Parse error: ';
        $errorMixedKeys = 'Cannot mix keyed and unkeyed array entries in assignments';
        $errorEmptyKeyedEntry = 'Cannot use empty array entries in keyed array assignment';
        $errorReference = 'Cannot assign reference to non referenceable value';

        return [
            ['list() = []', $errorEmptyList],
            ['list("a") = [1]', $errorPhpParserSyntax],
            ['list("a" => _) = ["a" => 1]', $errorPhpParserSyntax],
            ['["a"] = [1]', $errorNonVariableAssign],
            ['[] = []', $errorEmptyList],
            ['[,] = [1,2]', $errorEmptyList],
            ['[,,] = [1,2,3]', $errorEmptyList],
            ['[OBJ] = [1]', $errorNonVariableAssign],
            ['[OBJ[0]] = [1]', $errorNonVariableAssign],
            ['[C::OBJ] = [1]', $errorNonVariableAssign],
            ['[C::OBJ[0]] = [1]', $errorNonVariableAssign],
            ['[f()] = [1]', $errorNonVariableAssign],
            ['[$a->b()] = [1]', $errorNonVariableAssign],
            ['[C::f()] = [1]', $errorNonVariableAssign],
            ['[$this] = [1]', 'Cannot re-assign $this'],

            // nested patterns
            ['[$a, []] = [1, []]', $errorEmptyList],
            ['[$a, [[]]] = [1, [[]]]', $errorEmptyList],
            ['["a" => []] = ["a" => []]', $errorEmptyList],
            ['list($a, list()) = [1, []]', $errorEmptyList],
            ['list($a, list(,)) = [1, []]', $errorEmptyList],
            ['[$a, ["b"]] = [1, [2]]', $errorNonVariableAssign],
            ['[$a, [OBJ]] = [1, [2]]', $errorNonVariableAssign],
            ['[$a, [$b][0]] = [1, 2]', $errorNonVariableAssign],
            ['[$a, [f()]] = [1, [2]]', $errorNonVariableAssign],
            ['[$a, [$b->c()]] = [1, [2]]', $errorNonVariableAssign],
            ['list($a, list(C::f())) = [1, [2]]', $errorNonVariableAssign],
            ['[$a, [$this]] = [1, [2]]', 'Cannot re-assign $this'],

            // keyed and unkeyed entries
            ['[$a, "b" => $b] = [1, "b" => 2]', $errorMixedKeys],
            ['["a" => $a, $b] = ["a" => 1, 2]', $errorMixedKeys],
            ['[$a, [$b, "c" => $c]] = [1, [2, "c" => 3]]', $errorMixedKeys],
            ['list($a, list("b" => $b, $c)) = [1, ["b" => 2, 3]]', $errorMixedKeys],
            ['["a" => $a, , "b" => $b] = ["a" => 1, "b" => 2]', $errorEmptyKeyedEntry],
            ['[$a, [, "b" => $b]] = [1, ["b" => 2]]', $errorEmptyKeyedEntry],
            ['list("a" => $a,,) = ["a" => 1]', $errorEmptyKeyedEntry],

            // references need something to refer to
            ['[&$a] = [1]', $errorReference],
            ['[$a, [&$b]] = [1, [2]]', $errorReference],
            ['[[&$a]] = $b = [[1]]', $errorReference],
        ];
    }

    /**
     * PHP-Parser 4.0 rejects these as syntax errors, before they get to the ListPass.
     *
     * @dataProvider unsupportedSyntaxStatements
     */
    public function testProcessUnsupportedSyntax($code)
    {
        $this->expectException(ParseErrorException::class);

        $this->traverser->traverse($this->parse($code));
    }

    public function unsupportedSyntaxStatements()
    {
        return [
            ['[$a, list($b)] = [1, [2]]'],
            ['list($a, [$b]) = [1, [2]]'],
            ['list($a, array($b)) = [1, [2]]'],
            ['[$a, [$b, list($c)]] = [1, [2, [3]]]'],
            ['[...$a] = [1]'],
            ['[$a, [...$b]] = [1, [2]]'],
        ];
    }

    /**
     * @dataProvider validStatements
     */
    public function testProcessValidStatement($code)
    {
        $stmts = $this->parse($code);
        $this->traverser->traverse($stmts);
        $this->assertTrue(true);
    }

    public function validStatements()
    {
        return [
            ['list($a) = [1]'],
            ['list($x, $y) = [1, 2]'],
            ['[$a] = [1]'],
            ['list($b) = [2]'],
            ['[$x, $y] = [1, 2]'],
            ['[$a] = [1]'],
            ['[$x, $y] = [1, 2]'],
            ['["_" => $v] = ["_" => 1]'],
            ['[$a,] = [1,2,3]'],
            ['[,$b] = [1,2,3]'],
            ['[$a,,$c] = [1,2,3]'],
            ['[$a,,,] = [1,2,3]'],
            ['[$a[0], $a[1]] = [1, 2]'],
            ['[$a[0][0][0], $a[0][0][1]] = [1, 2]'],
            ['[$a->b, $a->c] = [1, 2]'],
            ['[$a->b[0], $a->c[1]] = [1, 2]'],
            ['[$a[0]->b[0], $a[0]->c[1]] = [1, 2]'],
            ['[$a[$b->c + $b->d]] = [1]'],
            ['[$a->c()->d, $a->c()->e] = [1, 2]'],
            ['[x()->a, x()->b] = [1, 2]'],
            ['[C::$a] = [1]'],
            ['[C::$a[0], C::$b->c] = [1, 2]'],
            ['[$a::$b] = [1]'],
            ['[C::f()->a] = [1]'],
            ['[f()[0], [$a->b()->c]] = [1, [2]]'],
            ['[[$a, $b], $c] = [[1, 2], 3]'],
            ['[$a, [$b, [$c, C::$d]]] = [1, [2, [3, 4]]]'],
            ['[[, $b], $c] = [[1, 2], 3]'],
            ['list($a, list($b)) = [1, [2]]'],
            ['["a" => ["b" => $b]] = ["a" => ["b" => 1]]'],
            ['["a" => [$b, $c]] = ["a" => [1, 2]]'],
            ['[$a, ["b" => $b]] = [1, ["b" => 2]]'],
            ['list("a" => $a,) = ["a" => 1]'],
            ['list($a, list("b" => $b,)) = [1, ["b" => 2]]'],
            ['[&$a, [&$b]] = $c'],
            ['[[&$a]] = C::$b'],
            ['[[&$a]] = x()'],
            ['[&$a] = C::f()'],
        ];
    }

    /**
     * @requires PHP >= 8.1
     */
    public function testNestedGlobalsAssignment()
    {
        $this->expectException(ParseErrorException::class);
        $this->expectExceptionMessage('$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax');

        $this->traverser->traverse($this->parse('[$GLOBALS["a"], [$GLOBALS]] = [1, [2]]'));
    }

    /**
     * @requires PHP >= 8.5
     */
    public function testReferenceToPipeResult()
    {
        if (!\class_exists(Pipe::class)) {
            $this->markTestSkipped('This PHP-Parser version does not support the pipe operator.');
        }

        $this->traverser->traverse($this->parse('[&$a] = [1] |> array_reverse(...)'));

        $this->expectException(ParseErrorException::class);
        $this->expectExceptionMessage('Assignments can only happen to writable values');

        $this->traverser->traverse($this->parse('[$a |> f(...)] = [1]'));
    }

    public function testCleanedNestedAssignment()
    {
        $a = $c = null;
        $object = new \stdClass();
        $source = [1, ['k' => [2, 3]]];

        $cleaner = new CodeCleaner();
        eval($cleaner->clean(['[$a, ["k" => [$object->b, $c]]] = $source;']));
        $this->assertSame([1, 2, 3], [$a, $object->b, $c]);

        eval($cleaner->clean(['[, ["k" => [&$ref]]] = $source;']));
        $ref = 'changed';
        $this->assertSame([1, ['k' => ['changed', 3]]], $source);
    }

    /**
     * @dataProvider constantPropertyStatements
     */
    public function testConstantPropertyAssignment($code)
    {
        $stmts = $this->parseConstantPropertyStatement($code);
        $expected = $this->prettyPrint($stmts);

        if (\PHP_VERSION_ID < 80600) {
            $this->expectException(ParseErrorException::class);
            $this->expectExceptionMessage('Assignments can only happen to writable values');
        }

        $this->assertSame($expected, $this->prettyPrint($this->traverse($stmts)));
    }

    public function constantPropertyStatements()
    {
        return [
            ['[OBJ->value] = [1]'],
            ['[OBJ->items[0]] = [1]'],
            ['[OBJ[0]->value] = [1]'],
            ['[C::OBJ->value] = [1]'],
            ['[C::OBJ->items[0]] = [1]'],
            ['[C::OBJ[0]->value] = [1]'],
            ['list(OBJ->value, C::OBJ->value) = [1, 2]'],
        ];
    }

    /**
     * @requires PHP >= 8.6
     */
    public function testCleanedConstantPropertyAssignment()
    {
        if (!\method_exists(FuncCall::class, 'isPartialFunctionApplication')) {
            $this->markTestSkipped('Requires PHP-Parser 5.9 or newer.');
        }

        $object = (object) ['value' => null, 'items' => []];
        $constant = 'PSYSH_LIST_OBJECT_'.\uniqid();
        \define($constant, $object);

        $cleaner = new CodeCleaner();
        $code = '$class = new class { const OBJECT = \\'.$constant.'; };'.
            '[\\'.$constant.'->value, $class::OBJECT->items[0]] = [42, 23];';
        eval($cleaner->clean([$code]));

        $this->assertSame(42, $object->value);
        $this->assertSame([23], $object->items);
    }

    private function parseConstantPropertyStatement(string $code): array
    {
        try {
            return $this->parse($code);
        } catch (ParseErrorException $e) {
            if (\method_exists(FuncCall::class, 'isPartialFunctionApplication')) {
                throw $e;
            }

            $this->markTestSkipped('This PHP-Parser version does not support constant property access.');
        }
    }
}
