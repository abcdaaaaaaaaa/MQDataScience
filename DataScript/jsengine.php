<?php
final class JsUndefined
{
    private static $instance;

    public static function get()
    {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }
}

class JsError extends Exception
{
    public $value;

    public function __construct($value)
    {
        $this->value = $value;
        parent::__construct(is_string($value) ? $value : 'JavaScript error');
    }
}

class JsObject
{
    public $props = [];
    public $isArray = false;

    public function __construct($props = [], $isArray = false)
    {
        $this->props = $props;
        $this->isArray = $isArray;
    }

    public function get($key)
    {
        if ($this->isArray && $key === 'length') return (float)count($this->props);
        return array_key_exists($key, $this->props) ? $this->props[$key] : JsUndefined::get();
    }

    public function set($key, $value)
    {
        if ($this->isArray && ctype_digit((string)$key)) {
            for ($i = count($this->props); $i < (int)$key; $i++) $this->props[$i] = JsUndefined::get();
        }
        $this->props[$key] = $value;
    }
}

class JsNamespace extends JsObject
{
    private $scope;
    private $names;

    public function __construct($scope, $names)
    {
        $this->scope = $scope;
        $this->names = $names;
    }

    public function get($key)
    {
        return isset($this->names[$key]) ? $this->scope->vars[$this->names[$key]] : JsUndefined::get();
    }

    public function set($key, $value)
    {
        throw new JsError('Cannot assign to an imported module');
    }
}

class JsScope
{
    public $vars = [];
    public $parent;

    public function __construct($parent = null)
    {
        $this->parent = $parent;
    }

    public function find($name)
    {
        for ($scope = $this; $scope; $scope = $scope->parent) {
            if (array_key_exists($name, $scope->vars)) return $scope;
        }
        return null;
    }
}

class JsParser
{
    private $tokens = [];
    private $pos = 0;
    private static $binary = [
        '??' => 1, '||' => 2, '&&' => 3, '|' => 4, '^' => 5, '&' => 6,
        '==' => 7, '!=' => 7, '===' => 7, '!==' => 7,
        '<' => 8, '>' => 8, '<=' => 8, '>=' => 8, 'in' => 8,
        '<<' => 9, '>>' => 9, '+' => 10, '-' => 10, '*' => 11, '/' => 11, '%' => 11, '**' => 12
    ];
    private static $assignments = ['=', '+=', '-=', '*=', '/=', '%=', '**=', '??=', '||=', '&&='];

    public function __construct($source)
    {
        $this->tokenize($source);
    }

    private function tokenize($source)
    {
        $punctuators = '===|!==|\*\*=|\.\.\.|\?\?=|\|\|=|&&=|=>|==|!=|<=|>=|&&|\|\||\?\?|\?\.(?!\d)|\+\+|--|\+=|-=|\*=|\/=|%=|\*\*|<<|>>|[{}()\[\];,<>+\-*\/%&|^!~?:=.]';
        $pattern = '@\G(?:(?<space>\s+|//[^\n]*|/\*.*?\*/)|(?<number>0[xX][0-9a-fA-F]+|(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?)|(?<string>"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\')|(?<name>[A-Za-z_$][\w$]*)|(?<template>`)|(?<punctuator>' . $punctuators . '))@s';
        $offset = 0;
        $length = strlen($source);
        $newline = false;
        while ($offset < $length) {
            if (!preg_match($pattern, $source, $match, 0, $offset)) {
                throw new RuntimeException('Unsupported JavaScript near: ' . substr($source, $offset, 40));
            }
            $offset += strlen($match[0]);
            if (isset($match['space']) && $match['space'] !== '') {
                if (strpos($match[0], "\n") !== false) $newline = true;
                continue;
            }
            if (isset($match['number']) && $match['number'] !== '') {
                $value = stripos($match[0], '0x') === 0 ? (float)hexdec($match[0]) : (float)$match[0];
                $this->tokens[] = ['number', $value, $newline];
            } elseif (isset($match['string']) && $match['string'] !== '') {
                $this->tokens[] = ['string', self::unescape(substr($match[0], 1, -1)), $newline];
            } elseif (isset($match['name']) && $match['name'] !== '') {
                $this->tokens[] = ['name', $match[0], $newline];
            } elseif (isset($match['template']) && $match['template'] !== '') {
                $this->tokens[] = ['template', $this->readTemplate($source, $offset), $newline];
            } else {
                $this->tokens[] = ['punctuator', $match[0], $newline];
            }
            $newline = false;
        }
        $this->tokens[] = ['end', null, true];
    }

    private static function unescape($text)
    {
        return preg_replace_callback('~\\\\(u\{[0-9a-fA-F]+\}|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{2}|\r\n|.)~s', function ($match) {
            $code = $match[1];
            $simple = ['n' => "\n", 't' => "\t", 'r' => "\r", 'b' => "\x08", 'f' => "\f", 'v' => "\v", '0' => "\0", "\n" => '', "\r\n" => ''];
            if (isset($simple[$code])) return $simple[$code];
            if (strlen($code) > 1) return html_entity_decode('&#x' . trim(substr($code, 1), '{}') . ';', ENT_QUOTES, 'UTF-8');
            return $code;
        }, $text);
    }

    private function readTemplate($source, &$offset)
    {
        $parts = [];
        $text = '';
        $length = strlen($source);
        while ($offset < $length) {
            $char = $source[$offset];
            if ($char === '`') {
                $offset++;
                $parts[] = self::unescape($text);
                return $parts;
            }
            if ($char === '\\') {
                $text .= substr($source, $offset, 2);
                $offset += 2;
                continue;
            }
            if ($char === '$' && $offset + 1 < $length && $source[$offset + 1] === '{') {
                $parts[] = self::unescape($text);
                $text = '';
                $start = $offset + 2;
                $depth = 1;
                for ($offset = $start; $offset < $length && $depth > 0; $offset++) {
                    if ($source[$offset] === '{') $depth++;
                    if ($source[$offset] === '}') $depth--;
                }
                $parser = new JsParser(substr($source, $start, $offset - $start - 1));
                $parts[] = $parser->expression();
                continue;
            }
            $text .= $char;
            $offset++;
        }
        throw new RuntimeException('Unterminated template in JavaScript');
    }

    private function is($value, $ahead = 0)
    {
        $token = $this->tokens[min($this->pos + $ahead, count($this->tokens) - 1)];
        return ($token[0] === 'punctuator' || $token[0] === 'name') && $token[1] === $value;
    }

    private function accept($value)
    {
        if (!$this->is($value)) return false;
        $this->pos++;
        return true;
    }

    private function expect($value)
    {
        if (!$this->accept($value)) $this->fail("expected $value");
    }

    private function fail($reason)
    {
        $token = $this->tokens[$this->pos];
        throw new RuntimeException("Unsupported JavaScript: $reason near " . json_encode($token[1]));
    }

    private function name()
    {
        $token = $this->tokens[$this->pos];
        if ($token[0] !== 'name') $this->fail('expected a name');
        $this->pos++;
        return $token[1];
    }

    private function endStatement()
    {
        if ($this->accept(';') || $this->is('}') || $this->tokens[$this->pos][2]) return;
        $this->fail('expected ;');
    }

    public function program()
    {
        $body = [];
        while ($this->tokens[$this->pos][0] !== 'end') $body[] = $this->statement();
        return $body;
    }

    private function block()
    {
        $this->expect('{');
        $body = [];
        while (!$this->accept('}')) {
            if ($this->tokens[$this->pos][0] === 'end') $this->fail('expected }');
            $body[] = $this->statement();
        }
        return $body;
    }

    private function statement()
    {
        $token = $this->tokens[$this->pos];
        if ($this->accept(';')) return ['block', []];
        if ($this->is('{')) return ['block', $this->block()];
        if ($token[0] === 'name') {
            switch ($token[1]) {
                case 'import': return $this->importStatement();
                case 'export': return $this->exportStatement();
                case 'let': case 'const': case 'var':
                    $node = $this->declaration();
                    $this->endStatement();
                    return $node;
                case 'function':
                    $this->pos++;
                    $name = $this->name();
                    return ['function', $name, $this->functionRest()];
                case 'if':
                    $this->pos++;
                    $this->expect('(');
                    $test = $this->expression();
                    $this->expect(')');
                    $then = $this->statement();
                    return ['if', $test, $then, $this->accept('else') ? $this->statement() : null];
                case 'for': return $this->forStatement();
                case 'while':
                    $this->pos++;
                    $this->expect('(');
                    $test = $this->expression();
                    $this->expect(')');
                    return ['for', null, $test, null, $this->statement()];
                case 'do':
                    $this->pos++;
                    $body = $this->statement();
                    $this->expect('while');
                    $this->expect('(');
                    $test = $this->expression();
                    $this->expect(')');
                    $this->accept(';');
                    return ['do', $body, $test];
                case 'switch': return $this->switchStatement();
                case 'try': return $this->tryStatement();
                case 'return':
                    $this->pos++;
                    $next = $this->tokens[$this->pos];
                    $value = $this->is(';') || $this->is('}') || $next[2] ? null : $this->expression();
                    $this->endStatement();
                    return ['return', $value];
                case 'break': case 'continue':
                    $this->pos++;
                    $this->endStatement();
                    return [$token[1]];
                case 'throw':
                    $this->pos++;
                    $value = $this->expression();
                    $this->endStatement();
                    return ['throw', $value];
            }
        }
        $value = $this->expression();
        $this->endStatement();
        return ['expression', $value];
    }

    private function importStatement()
    {
        $this->pos++;
        $names = [];
        $namespace = null;
        if ($this->accept('*')) {
            $this->expect('as');
            $namespace = $this->name();
        } else {
            $this->expect('{');
            while (!$this->accept('}')) {
                $source = $this->name();
                $names[$this->accept('as') ? $this->name() : $source] = $source;
                if (!$this->is('}')) $this->expect(',');
            }
        }
        $this->expect('from');
        $path = $this->tokens[$this->pos++];
        if ($path[0] !== 'string') $this->fail('expected a module path');
        $this->endStatement();
        return ['import', $path[1], $namespace, $names];
    }

    private function exportStatement()
    {
        $this->pos++;
        if ($this->accept('{')) {
            $names = [];
            while (!$this->accept('}')) {
                $source = $this->name();
                $names[$this->accept('as') ? $this->name() : $source] = $source;
                if (!$this->is('}')) $this->expect(',');
            }
            $this->endStatement();
            return ['export', null, $names];
        }
        if ($this->is('default')) $this->fail('export default');
        $node = $this->statement();
        $names = [];
        if ($node[0] === 'function') $names[$node[1]] = $node[1];
        if ($node[0] === 'declare') {
            foreach ($node[2] as $item) {
                if ($item[0][0] !== 'id') $this->fail('exported pattern');
                $names[$item[0][1]] = $item[0][1];
            }
        }
        return ['export', $node, $names];
    }

    private function declaration()
    {
        $kind = $this->name();
        $items = [];
        do {
            $target = $this->primary();
            $items[] = [$target, $this->accept('=') ? $this->assignment() : null];
        } while ($this->accept(','));
        return ['declare', $kind, $items];
    }

    private function forStatement()
    {
        $this->pos++;
        $this->expect('(');
        $init = null;
        if (!$this->is(';')) {
            if ($this->is('let') || $this->is('const') || $this->is('var')) {
                if ($this->findLoopWord()) {
                    $this->pos++;
                    $target = $this->primary();
                    $word = $this->name();
                    $list = $this->expression();
                    $this->expect(')');
                    return ['each', $word, $target, $list, $this->statement()];
                }
                $init = $this->declaration();
            } else {
                $init = ['expression', $this->expression()];
            }
        }
        $this->expect(';');
        $test = $this->is(';') ? null : $this->expression();
        $this->expect(';');
        $update = $this->is(')') ? null : $this->expression();
        $this->expect(')');
        return ['for', $init, $test, $update, $this->statement()];
    }

    private function findLoopWord()
    {
        $depth = 0;
        for ($i = $this->pos + 1; $i < count($this->tokens); $i++) {
            $value = $this->tokens[$i][1];
            if ($this->tokens[$i][0] === 'punctuator') {
                if ($value === '(' || $value === '[' || $value === '{') $depth++;
                if ($value === ')' || $value === ']' || $value === '}') $depth--;
                if ($depth < 0 || ($depth === 0 && ($value === ';' || $value === '='))) return false;
            }
            if ($depth === 0 && $this->tokens[$i][0] === 'name' && ($value === 'of' || $value === 'in')) return true;
        }
        return false;
    }

    private function switchStatement()
    {
        $this->pos++;
        $this->expect('(');
        $value = $this->expression();
        $this->expect(')');
        $this->expect('{');
        $cases = [];
        while (!$this->accept('}')) {
            $test = null;
            if (!$this->accept('default')) {
                $this->expect('case');
                $test = $this->expression();
            }
            $this->expect(':');
            $body = [];
            while (!$this->is('case') && !$this->is('default') && !$this->is('}')) $body[] = $this->statement();
            $cases[] = [$test, $body];
        }
        return ['switch', $value, $cases];
    }

    private function tryStatement()
    {
        $this->pos++;
        $body = $this->block();
        $target = null;
        $handler = null;
        if ($this->accept('catch')) {
            if ($this->accept('(')) {
                $target = $this->primary();
                $this->expect(')');
            }
            $handler = $this->block();
        }
        return ['try', $body, $target, $handler, $this->accept('finally') ? $this->block() : null];
    }

    private function functionRest()
    {
        $this->expect('(');
        $params = $this->parameters();
        return ['closure', $params, $this->block(), false, false];
    }

    private function parameters()
    {
        $params = [];
        while (!$this->accept(')')) {
            if ($this->accept('...')) {
                $params[] = ['spread', $this->primary()];
            } else {
                $target = $this->primary();
                $params[] = $this->accept('=') ? ['assign', '=', $target, $this->assignment()] : $target;
            }
            if (!$this->is(')')) $this->expect(',');
        }
        return $params;
    }

    public function expression()
    {
        $node = $this->assignment();
        while ($this->accept(',')) $node = ['comma', $node, $this->assignment()];
        return $node;
    }

    private function isArrow()
    {
        if ($this->tokens[$this->pos][0] === 'name') return $this->is('=>', 1);
        if (!$this->is('(')) return false;
        $depth = 0;
        for ($i = $this->pos; $i < count($this->tokens); $i++) {
            if ($this->tokens[$i][0] !== 'punctuator') continue;
            $value = $this->tokens[$i][1];
            if ($value === '(' || $value === '[' || $value === '{') $depth++;
            if ($value === ')' || $value === ']' || $value === '}') $depth--;
            if ($depth === 0) return $this->is('=>', $i - $this->pos + 1);
        }
        return false;
    }

    private function assignment()
    {
        if ($this->isArrow()) {
            $params = $this->accept('(') ? $this->parameters() : [['id', $this->name()]];
            $this->expect('=>');
            if ($this->is('{')) return ['closure', $params, $this->block(), false, true];
            return ['closure', $params, $this->assignment(), true, true];
        }
        $node = $this->binary(0);
        if ($this->accept('?')) {
            $then = $this->assignment();
            $this->expect(':');
            return ['conditional', $node, $then, $this->assignment()];
        }
        $token = $this->tokens[$this->pos];
        if ($token[0] === 'punctuator' && in_array($token[1], self::$assignments, true)) {
            $this->pos++;
            return ['assign', $token[1], $node, $this->assignment()];
        }
        return $node;
    }

    private function binary($minimum)
    {
        $left = $this->unary();
        while (true) {
            $token = $this->tokens[$this->pos];
            if ($token[0] !== 'punctuator' && !($token[0] === 'name' && $token[1] === 'in')) return $left;
            if (!isset(self::$binary[$token[1]])) return $left;
            $level = self::$binary[$token[1]];
            if ($level <= $minimum) return $left;
            $this->pos++;
            $right = $this->binary($token[1] === '**' ? $level - 1 : $level);
            $left = ['binary', $token[1], $left, $right];
        }
    }

    private function unary()
    {
        $token = $this->tokens[$this->pos];
        if ($token[0] === 'punctuator' && in_array($token[1], ['!', '-', '+', '~'], true)) {
            $this->pos++;
            return ['unary', $token[1], $this->unary()];
        }
        if ($token[0] === 'punctuator' && ($token[1] === '++' || $token[1] === '--')) {
            $this->pos++;
            return ['update', $token[1], $this->unary(), true];
        }
        if ($token[0] === 'name' && in_array($token[1], ['typeof', 'void', 'delete'], true)) {
            $this->pos++;
            return ['unary', $token[1], $this->unary()];
        }
        $node = $this->postfix($this->primary());
        $next = $this->tokens[$this->pos];
        if ($next[0] === 'punctuator' && ($next[1] === '++' || $next[1] === '--') && !$next[2]) {
            $this->pos++;
            return ['update', $next[1], $node, false];
        }
        return $node;
    }

    private function postfix($node)
    {
        while (true) {
            if ($this->accept('.')) {
                $node = ['member', $node, ['value', $this->name()], false];
            } elseif ($this->accept('?.')) {
                if ($this->accept('[')) {
                    $node = ['member', $node, $this->expression(), true];
                    $this->expect(']');
                } else {
                    $node = ['member', $node, ['value', $this->name()], true];
                }
            } elseif ($this->accept('[')) {
                $node = ['member', $node, $this->expression(), false];
                $this->expect(']');
            } elseif ($this->accept('(')) {
                $node = ['call', $node, $this->items(')')];
            } else {
                return $node;
            }
        }
    }

    private function items($end)
    {
        $items = [];
        while (!$this->accept($end)) {
            if ($end === ']' && $this->accept(',')) {
                $items[] = null;
                continue;
            }
            $items[] = $this->accept('...') ? ['spread', $this->assignment()] : $this->assignment();
            if (!$this->is($end)) $this->expect(',');
        }
        return $items;
    }

    private function primary()
    {
        $token = $this->tokens[$this->pos++];
        if ($token[0] === 'number' || $token[0] === 'string') return ['value', $token[1]];
        if ($token[0] === 'template') return ['template', $token[1]];
        if ($token[0] === 'name') {
            switch ($token[1]) {
                case 'true': return ['value', true];
                case 'false': return ['value', false];
                case 'null': return ['value', null];
                case 'undefined': return ['value', JsUndefined::get()];
                case 'this': return ['this'];
                case 'function':
                    if (!$this->is('(')) $this->name();
                    return $this->functionRest();
                case 'new': case 'class': case 'async': case 'await': case 'yield':
                    $this->pos--;
                    $this->fail($token[1]);
            }
            return ['id', $token[1]];
        }
        if ($token[1] === '(') {
            $node = $this->expression();
            $this->expect(')');
            return $node;
        }
        if ($token[1] === '[') return ['array', $this->items(']')];
        if ($token[1] === '{') return $this->objectLiteral();
        $this->pos--;
        $this->fail('unexpected token');
    }

    private function objectLiteral()
    {
        $items = [];
        while (!$this->accept('}')) {
            if ($this->accept('...')) {
                $items[] = [null, $this->assignment()];
            } else {
                $token = $this->tokens[$this->pos++];
                if ($token[0] === 'punctuator' && $token[1] === '[') {
                    $key = $this->assignment();
                    $this->expect(']');
                } elseif ($token[0] === 'punctuator' || $token[0] === 'end' || $token[0] === 'template') {
                    $this->pos--;
                    $this->fail('object key');
                } else {
                    $key = ['value', $token[1]];
                }
                if ($this->accept(':')) {
                    $items[] = [$key, $this->assignment()];
                } elseif ($this->is('(')) {
                    $items[] = [$key, $this->functionRest()];
                } else {
                    $value = ['id', $token[1]];
                    $items[] = [$key, $this->accept('=') ? ['assign', '=', $value, $this->assignment()] : $value];
                }
            }
            if (!$this->is('}')) $this->expect(',');
        }
        return ['object', $items];
    }
}

class JsEngine
{
    public $window;
    private $modules = [];

    public function __construct()
    {
        $this->window = new JsObject();
        $window = $this->window;
        $window->props = [
            'window' => $window,
            'globalThis' => $window,
            'document' => new JsObject(),
            'NaN' => NAN,
            'Infinity' => INF,
            'Math' => $this->math(),
            'console' => new JsObject(['log' => function () { return JsUndefined::get(); }, 'error' => function () { return JsUndefined::get(); }]),
            'Object' => new JsObject([
                'keys' => function ($args) { return new JsObject(array_map('strval', array_keys($args[0]->props)), true); },
                'values' => function ($args) { return new JsObject(array_values($args[0]->props), true); }
            ]),
            'Number' => function ($args) { return self::number($args ? $args[0] : 0.0); },
            'String' => function ($args) { return self::text($args ? $args[0] : ''); },
            'Boolean' => function ($args) { return self::truthy($args ? $args[0] : false); },
            'isNaN' => function ($args) { return is_nan(self::number($args ? $args[0] : NAN)); },
            'isFinite' => function ($args) { return is_finite(self::number($args ? $args[0] : NAN)); },
            'parseFloat' => function ($args) { return self::leadingNumber($args, '~^\s*([+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?)~'); },
            'parseInt' => function ($args) { return self::leadingNumber($args, '~^\s*([+-]?\d+)~'); }
        ];
    }

    public function load($file)
    {
        $path = realpath($file);
        if ($path === false) throw new RuntimeException('JavaScript file not found: ' . basename($file));
        if (isset($this->modules[$path])) return $this->modules[$path];
        $parser = new JsParser((string)file_get_contents($path));
        $program = $parser->program();
        $scope = new JsScope();
        $exports = [];
        foreach ($program as $node) {
            if ($node[0] === 'export') $exports += $node[2];
        }
        $this->modules[$path] = new JsNamespace($scope, $exports);
        foreach ($program as $node) {
            if ($node[0] !== 'import') continue;
            $module = $this->load(dirname($path) . '/' . $node[1]);
            if ($node[2] !== null) $scope->vars[$node[2]] = $module;
            foreach ($node[3] as $local => $source) $scope->vars[$local] = $module->get($source);
        }
        $this->run($program, $scope);
        return $this->modules[$path];
    }

    public function call($name, $args = [])
    {
        $function = $this->window->get($name);
        if (!($function instanceof Closure)) throw new RuntimeException("JavaScript function not found: $name");
        return $function($args, $this->window);
    }

    private function math()
    {
        $functions = [];
        foreach (['sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'sinh', 'cosh', 'tanh', 'exp', 'floor', 'ceil', 'abs'] as $name) {
            $functions[$name] = function ($args) use ($name) { return (float)$name(self::number($args[0])); };
        }
        foreach (['log' => M_E, 'log10' => 10, 'log2' => 2] as $name => $base) {
            $functions[$name] = function ($args) use ($name) {
                $value = self::number($args[0]);
                if ($name === 'log2') return log($value, 2);
                return $name === 'log' ? log($value) : log10($value);
            };
        }
        $functions['sqrt'] = function ($args) { return sqrt(self::number($args[0])); };
        $functions['cbrt'] = function ($args) { $x = self::number($args[0]); return $x < 0 ? -pow(-$x, 1 / 3) : pow($x, 1 / 3); };
        $functions['trunc'] = function ($args) { $x = self::number($args[0]); return $x < 0 ? ceil($x) : floor($x); };
        $functions['sign'] = function ($args) { $x = self::number($args[0]); return is_nan($x) ? NAN : (float)($x <=> 0.0); };
        $functions['round'] = function ($args) { $x = self::number($args[0]); return is_finite($x) ? floor($x + 0.5) : $x; };
        $functions['pow'] = function ($args) { return self::power(self::number($args[0]), self::number($args[1])); };
        $functions['atan2'] = function ($args) { return atan2(self::number($args[0]), self::number($args[1])); };
        $functions['min'] = function ($args) { return self::extreme($args, -1); };
        $functions['max'] = function ($args) { return self::extreme($args, 1); };
        return new JsObject($functions + ['PI' => M_PI, 'E' => M_E, 'LN10' => M_LN10, 'LN2' => M_LN2, 'SQRT2' => M_SQRT2]);
    }

    private static function extreme($args, $direction)
    {
        $result = -$direction * INF;
        foreach ($args as $arg) {
            $value = self::number($arg);
            if (is_nan($value)) return NAN;
            if (($value <=> $result) === $direction) $result = $value;
        }
        return $result;
    }

    private static function power($base, $exponent)
    {
        if (is_nan($exponent) || (abs($base) === 1.0 && is_infinite($exponent))) return NAN;
        if ($base == 0 && $exponent < 0) return INF;
        return (float)pow($base, $exponent);
    }

    private static function divide($left, $right)
    {
        if ($right != 0 || is_nan($right)) return $left / $right;
        if ($left == 0 || is_nan($left)) return NAN;
        $negative = ($left < 0) !== (strpos((string)$right, '-') === 0);
        return $negative ? -INF : INF;
    }

    private static function leadingNumber($args, $pattern)
    {
        return $args && preg_match($pattern, self::text($args[0]), $match) ? (float)$match[1] : NAN;
    }

    public static function number($value)
    {
        if (is_float($value)) return $value;
        if (is_int($value) || is_bool($value)) return (float)$value;
        if ($value === null) return 0.0;
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') return 0.0;
            return is_numeric($value) ? (float)$value : NAN;
        }
        return NAN;
    }

    public static function text($value)
    {
        if (is_string($value)) return $value;
        if (is_int($value)) return (string)$value;
        if (is_float($value)) {
            if (is_nan($value)) return 'NaN';
            if (is_infinite($value)) return $value > 0 ? 'Infinity' : '-Infinity';
            if ($value == 0) return '0';
            if (floor($value) === $value && abs($value) < 1e21) return number_format($value, 0, '.', '');
            return json_encode($value);
        }
        if (is_bool($value)) return $value ? 'true' : 'false';
        if ($value === null) return 'null';
        if ($value instanceof JsUndefined) return 'undefined';
        if ($value instanceof JsObject && $value->isArray) {
            return implode(',', array_map(function ($item) {
                return $item === null || $item instanceof JsUndefined ? '' : self::text($item);
            }, $value->props));
        }
        return $value instanceof Closure ? 'function' : '[object Object]';
    }

    public static function truthy($value)
    {
        if (is_float($value)) return $value != 0 && !is_nan($value);
        return !($value === false || $value === null || $value === '' || $value === 0 || $value instanceof JsUndefined);
    }

    private static function isNothing($value)
    {
        return $value === null || $value instanceof JsUndefined;
    }

    private static function looseEqual($left, $right)
    {
        if (self::isNothing($left) || self::isNothing($right)) return self::isNothing($left) && self::isNothing($right);
        if (gettype($left) === gettype($right)) return $left === $right;
        if (is_object($left) || is_object($right)) return self::text($left) === self::text($right);
        return self::number($left) === self::number($right);
    }

    private static function typeName($value)
    {
        if ($value instanceof JsUndefined) return 'undefined';
        if ($value instanceof Closure) return 'function';
        if (is_float($value) || is_int($value)) return 'number';
        if (is_string($value)) return 'string';
        return is_bool($value) ? 'boolean' : 'object';
    }

    private function run($body, $scope)
    {
        foreach ($body as $node) {
            $function = $node[0] === 'export' && $node[1] ? $node[1] : $node;
            if ($function[0] === 'function') $scope->vars[$function[1]] = $this->evaluate($function[2], $scope);
        }
        foreach ($body as $node) {
            $signal = $this->execute($node, $scope);
            if ($signal !== null) return $signal;
        }
        return null;
    }

    private function execute($node, $scope)
    {
        switch ($node[0]) {
            case 'expression':
                $this->evaluate($node[1], $scope);
                return null;
            case 'declare':
                foreach ($node[2] as $item) {
                    $this->assign($item[0], $item[1] === null ? JsUndefined::get() : $this->evaluate($item[1], $scope), $scope, true);
                }
                return null;
            case 'export':
                return $node[1] ? $this->execute($node[1], $scope) : null;
            case 'function': case 'import':
                return null;
            case 'block':
                return $this->run($node[1], new JsScope($scope));
            case 'if':
                if (self::truthy($this->evaluate($node[1], $scope))) return $this->execute($node[2], $scope);
                return $node[3] ? $this->execute($node[3], $scope) : null;
            case 'return':
                return ['return', $node[1] ? $this->evaluate($node[1], $scope) : JsUndefined::get()];
            case 'break': case 'continue':
                return $node;
            case 'throw':
                throw new JsError($this->evaluate($node[1], $scope));
            case 'for':
                $inner = new JsScope($scope);
                if ($node[1]) $this->execute($node[1], $inner);
                while (!$node[2] || self::truthy($this->evaluate($node[2], $inner))) {
                    $signal = $this->execute($node[4], $inner);
                    if ($signal !== null && $signal[0] === 'break') return null;
                    if ($signal !== null && $signal[0] === 'return') return $signal;
                    $next = new JsScope($scope);
                    $next->vars = $inner->vars;
                    $inner = $next;
                    if ($node[3]) $this->evaluate($node[3], $inner);
                }
                return null;
            case 'do':
                do {
                    $signal = $this->execute($node[1], $scope);
                    if ($signal !== null && $signal[0] === 'break') return null;
                    if ($signal !== null && $signal[0] === 'return') return $signal;
                } while (self::truthy($this->evaluate($node[2], $scope)));
                return null;
            case 'each':
                $list = $this->evaluate($node[3], $scope);
                $items = $node[1] === 'in' ? array_map('strval', array_keys($list->props)) : $this->listItems($list);
                foreach ($items as $item) {
                    $inner = new JsScope($scope);
                    $this->assign($node[2], $item, $inner, true);
                    $signal = $this->execute($node[4], $inner);
                    if ($signal !== null && $signal[0] === 'break') return null;
                    if ($signal !== null && $signal[0] === 'return') return $signal;
                }
                return null;
            case 'switch':
                return $this->executeSwitch($node, $scope);
            case 'try':
                return $this->executeTry($node, $scope);
        }
        throw new RuntimeException('Unsupported JavaScript statement: ' . $node[0]);
    }

    private function executeSwitch($node, $scope)
    {
        $value = $this->evaluate($node[1], $scope);
        $inner = new JsScope($scope);
        $start = null;
        foreach ($node[2] as $index => $case) {
            if ($case[0] !== null && $this->evaluate($case[0], $inner) === $value) {
                $start = $index;
                break;
            }
        }
        if ($start === null) {
            foreach ($node[2] as $index => $case) {
                if ($case[0] === null) $start = $index;
            }
        }
        if ($start === null) return null;
        for ($i = $start; $i < count($node[2]); $i++) {
            $signal = $this->run($node[2][$i][1], $inner);
            if ($signal !== null) return $signal[0] === 'break' ? null : $signal;
        }
        return null;
    }

    private function executeTry($node, $scope)
    {
        $signal = null;
        try {
            $signal = $this->run($node[1], new JsScope($scope));
        } catch (JsError $error) {
            if ($node[3] === null) throw $error;
            $inner = new JsScope($scope);
            if ($node[2]) $this->assign($node[2], $error->value, $inner, true);
            $signal = $this->run($node[3], $inner);
        } finally {
            if ($node[4] !== null) {
                $last = $this->run($node[4], new JsScope($scope));
                if ($last !== null) return $last;
            }
        }
        return $signal;
    }

    private function listItems($list)
    {
        if (is_string($list)) return preg_split('//u', $list, -1, PREG_SPLIT_NO_EMPTY);
        if ($list instanceof JsObject && $list->isArray) return $list->props;
        throw new JsError('Value is not iterable');
    }

    private function assign($target, $value, $scope, $declare = false)
    {
        switch ($target[0]) {
            case 'id':
                if ($declare) {
                    $scope->vars[$target[1]] = $value;
                } elseif ($owner = $scope->find($target[1])) {
                    $owner->vars[$target[1]] = $value;
                } elseif (array_key_exists($target[1], $this->window->props)) {
                    $this->window->props[$target[1]] = $value;
                } else {
                    throw new JsError($target[1] . ' is not defined');
                }
                return;
            case 'member':
                $object = $this->evaluate($target[1], $scope);
                if (!($object instanceof JsObject)) throw new JsError('Cannot set a property of ' . self::text($object));
                $object->set(self::text($this->evaluate($target[2], $scope)), $value);
                return;
            case 'assign':
                $this->assign($target[2], $value instanceof JsUndefined ? $this->evaluate($target[3], $scope) : $value, $scope, $declare);
                return;
            case 'array':
                $items = array_values($this->listItems($value));
                foreach ($target[1] as $index => $item) {
                    if ($item === null) continue;
                    if ($item[0] === 'spread') {
                        $this->assign($item[1], new JsObject(array_slice($items, $index), true), $scope, $declare);
                    } else {
                        $this->assign($item, array_key_exists($index, $items) ? $items[$index] : JsUndefined::get(), $scope, $declare);
                    }
                }
                return;
            case 'object':
                $used = [];
                foreach ($target[1] as $item) {
                    if ($item[0] === null) {
                        $this->assign($item[1], new JsObject(array_diff_key($value->props, $used)), $scope, $declare);
                        continue;
                    }
                    $key = self::text($this->evaluate($item[0], $scope));
                    $used[$key] = true;
                    $this->assign($item[1], $this->property($value, $key), $scope, $declare);
                }
                return;
        }
        throw new RuntimeException('Unsupported JavaScript assignment');
    }

    private function arguments($nodes, $scope)
    {
        $values = [];
        foreach ($nodes as $node) {
            if ($node === null) {
                $values[] = JsUndefined::get();
            } elseif ($node[0] === 'spread') {
                foreach ($this->listItems($this->evaluate($node[1], $scope)) as $item) $values[] = $item;
            } else {
                $values[] = $this->evaluate($node, $scope);
            }
        }
        return $values;
    }

    private function closure($node, $scope)
    {
        return function ($args, $self = null) use ($node, $scope) {
            $inner = new JsScope($scope);
            if (!$node[4]) $inner->vars['this'] = $self === null ? JsUndefined::get() : $self;
            foreach ($node[1] as $index => $param) {
                if ($param[0] === 'spread') {
                    $this->assign($param[1], new JsObject(array_slice($args, $index), true), $inner, true);
                } else {
                    $this->assign($param, array_key_exists($index, $args) ? $args[$index] : JsUndefined::get(), $inner, true);
                }
            }
            if ($node[3]) return $this->evaluate($node[2], $inner);
            $signal = $this->run($node[2], $inner);
            return $signal !== null && $signal[0] === 'return' ? $signal[1] : JsUndefined::get();
        };
    }

    private function evaluate($node, $scope)
    {
        switch ($node[0]) {
            case 'value':
                return $node[1];
            case 'id':
                $owner = $scope->find($node[1]);
                if ($owner) return $owner->vars[$node[1]];
                if (array_key_exists($node[1], $this->window->props)) return $this->window->props[$node[1]];
                throw new JsError($node[1] . ' is not defined');
            case 'this':
                $owner = $scope->find('this');
                return $owner ? $owner->vars['this'] : JsUndefined::get();
            case 'template':
                $text = '';
                foreach ($node[1] as $part) $text .= is_string($part) ? $part : self::text($this->evaluate($part, $scope));
                return $text;
            case 'array':
                return new JsObject($this->arguments($node[1], $scope), true);
            case 'object':
                $object = new JsObject();
                foreach ($node[1] as $item) {
                    $value = $this->evaluate($item[1], $scope);
                    if ($item[0] === null) {
                        if ($value instanceof JsObject) $object->props = array_replace($object->props, $value->props);
                    } else {
                        $object->props[self::text($this->evaluate($item[0], $scope))] = $value;
                    }
                }
                return $object;
            case 'closure':
                return $this->closure($node, $scope);
            case 'comma':
                $this->evaluate($node[1], $scope);
                return $this->evaluate($node[2], $scope);
            case 'conditional':
                return $this->evaluate(self::truthy($this->evaluate($node[1], $scope)) ? $node[2] : $node[3], $scope);
            case 'member':
                $object = $this->evaluate($node[1], $scope);
                if ($node[3] && self::isNothing($object)) return JsUndefined::get();
                return $this->property($object, self::text($this->evaluate($node[2], $scope)));
            case 'call':
                return $this->evaluateCall($node, $scope);
            case 'unary':
                return $this->evaluateUnary($node, $scope);
            case 'update':
                $old = self::number($this->evaluate($node[2], $scope));
                $new = $node[1] === '++' ? $old + 1 : $old - 1;
                $this->assign($node[2], $new, $scope);
                return $node[3] ? $new : $old;
            case 'assign':
                return $this->evaluateAssign($node, $scope);
            case 'binary':
                $left = $this->evaluate($node[2], $scope);
                if ($node[1] === '&&') return self::truthy($left) ? $this->evaluate($node[3], $scope) : $left;
                if ($node[1] === '||') return self::truthy($left) ? $left : $this->evaluate($node[3], $scope);
                if ($node[1] === '??') return self::isNothing($left) ? $this->evaluate($node[3], $scope) : $left;
                return $this->operate($node[1], $left, $this->evaluate($node[3], $scope));
        }
        throw new RuntimeException('Unsupported JavaScript expression: ' . $node[0]);
    }

    private function evaluateCall($node, $scope)
    {
        $self = null;
        if ($node[1][0] === 'member') {
            $self = $this->evaluate($node[1][1], $scope);
            if ($node[1][3] && self::isNothing($self)) return JsUndefined::get();
            $function = $this->property($self, self::text($this->evaluate($node[1][2], $scope)));
        } else {
            $function = $this->evaluate($node[1], $scope);
        }
        if (!($function instanceof Closure)) throw new JsError('Value is not a function');
        return $function($this->arguments($node[2], $scope), $self);
    }

    private function evaluateUnary($node, $scope)
    {
        if ($node[1] === 'typeof' && $node[2][0] === 'id' && !$scope->find($node[2][1]) && !array_key_exists($node[2][1], $this->window->props)) return 'undefined';
        if ($node[1] === 'delete') {
            $object = $this->evaluate($node[2][1], $scope);
            unset($object->props[self::text($this->evaluate($node[2][2], $scope))]);
            return true;
        }
        $value = $this->evaluate($node[2], $scope);
        switch ($node[1]) {
            case '!': return !self::truthy($value);
            case '-': return -self::number($value);
            case '+': return self::number($value);
            case '~': return (float)~(int)self::number($value);
            case 'typeof': return self::typeName($value);
        }
        return JsUndefined::get();
    }

    private function evaluateAssign($node, $scope)
    {
        if ($node[1] === '=') {
            $value = $this->evaluate($node[3], $scope);
            $this->assign($node[2], $value, $scope);
            return $value;
        }
        $operator = substr($node[1], 0, -1);
        $current = $this->evaluate($node[2], $scope);
        if ($operator === '&&' && !self::truthy($current)) return $current;
        if ($operator === '||' && self::truthy($current)) return $current;
        if ($operator === '??' && !self::isNothing($current)) return $current;
        $value = $this->evaluate($node[3], $scope);
        if (!in_array($operator, ['&&', '||', '??'], true)) $value = $this->operate($operator, $current, $value);
        $this->assign($node[2], $value, $scope);
        return $value;
    }

    private function operate($operator, $left, $right)
    {
        switch ($operator) {
            case '===': return $left === $right;
            case '!==': return $left !== $right;
            case '==': return self::looseEqual($left, $right);
            case '!=': return !self::looseEqual($left, $right);
            case 'in': return $right instanceof JsObject && array_key_exists(self::text($left), $right->props);
            case '+':
                if (is_string($left) || is_string($right) || $left instanceof JsObject || $right instanceof JsObject) return self::text($left) . self::text($right);
                return self::number($left) + self::number($right);
        }
        if (is_string($left) && is_string($right) && in_array($operator, ['<', '>', '<=', '>='], true)) {
            $left = (float)strcmp($left, $right);
            $right = 0.0;
        }
        $left = self::number($left);
        $right = self::number($right);
        switch ($operator) {
            case '-': return $left - $right;
            case '*': return $left * $right;
            case '/': return self::divide($left, $right);
            case '%': return fmod($left, $right);
            case '**': return self::power($left, $right);
            case '<': return $left < $right;
            case '>': return $left > $right;
            case '<=': return $left <= $right;
            case '>=': return $left >= $right;
            case '&': return (float)((int)$left & (int)$right);
            case '|': return (float)((int)$left | (int)$right);
            case '^': return (float)((int)$left ^ (int)$right);
            case '<<': return (float)((int)$left << (int)$right);
            case '>>': return (float)((int)$left >> (int)$right);
        }
        throw new RuntimeException('Unsupported JavaScript operator: ' . $operator);
    }

    private function property($object, $key)
    {
        if (self::isNothing($object)) throw new JsError("Cannot read property $key of " . self::text($object));
        if ($object instanceof JsObject) {
            $value = $object->get($key);
            if (!($value instanceof JsUndefined) || !$object->isArray) return $value;
            return $this->arrayMethod($object, $key);
        }
        if (is_string($object)) return $this->stringMethod($object, $key);
        if (is_float($object) && $key === 'toFixed') {
            return function ($args) use ($object) { return number_format($object, $args ? (int)$args[0] : 0, '.', ''); };
        }
        return JsUndefined::get();
    }

    private function arrayMethod($array, $key)
    {
        switch ($key) {
            case 'push':
                return function ($args) use ($array) {
                    foreach ($args as $arg) $array->props[] = $arg;
                    return (float)count($array->props);
                };
            case 'forEach': case 'map': case 'filter': case 'some': case 'every': case 'find':
                return function ($args) use ($array, $key) {
                    $mapped = [];
                    foreach ($array->props as $index => $item) {
                        $result = $args[0]([$item, (float)$index, $array]);
                        if ($key === 'map') $mapped[] = $result;
                        if ($key === 'filter' && self::truthy($result)) $mapped[] = $item;
                        if ($key === 'some' && self::truthy($result)) return true;
                        if ($key === 'every' && !self::truthy($result)) return false;
                        if ($key === 'find' && self::truthy($result)) return $item;
                    }
                    if ($key === 'some' || $key === 'every') return $key === 'every';
                    return $key === 'map' || $key === 'filter' ? new JsObject($mapped, true) : JsUndefined::get();
                };
            case 'reduce':
                return function ($args) use ($array) {
                    $items = $array->props;
                    $total = count($args) > 1 ? $args[1] : array_shift($items);
                    $offset = count($array->props) - count($items);
                    foreach (array_values($items) as $index => $item) $total = $args[0]([$total, $item, (float)($index + $offset), $array]);
                    return $total;
                };
            case 'slice':
                return function ($args) use ($array) {
                    $start = $args ? (int)$args[0] : 0;
                    $count = count($array->props);
                    $end = count($args) > 1 ? (int)$args[1] : $count;
                    if ($start < 0) $start = max(0, $count + $start);
                    if ($end < 0) $end = $count + $end;
                    return new JsObject(array_slice($array->props, $start, max(0, $end - $start)), true);
                };
            case 'indexOf':
                return function ($args) use ($array) {
                    $index = array_search($args[0], $array->props, true);
                    return $index === false ? -1.0 : (float)$index;
                };
            case 'includes':
                return function ($args) use ($array) { return in_array($args[0], $array->props, true); };
            case 'join':
                return function ($args) use ($array) {
                    return implode($args ? self::text($args[0]) : ',', array_map([self::class, 'text'], $array->props));
                };
        }
        return JsUndefined::get();
    }

    private function stringMethod($string, $key)
    {
        switch ($key) {
            case 'length': return (float)mb_strlen($string, 'UTF-8');
            case 'toLowerCase': return function () use ($string) { return mb_strtolower($string, 'UTF-8'); };
            case 'toUpperCase': return function () use ($string) { return mb_strtoupper($string, 'UTF-8'); };
            case 'trim': return function () use ($string) { return trim($string); };
            case 'includes': return function ($args) use ($string) { return $args[0] === '' || strpos($string, self::text($args[0])) !== false; };
            case 'startsWith': return function ($args) use ($string) { return strncmp($string, self::text($args[0]), strlen(self::text($args[0]))) === 0; };
        }
        return JsUndefined::get();
    }
}
