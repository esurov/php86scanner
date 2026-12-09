<?php
// Fixture: code that runs on PHP 7.x but breaks / is deprecated on PHP 8.6.

class Legacy
{
    public function Legacy()   // PHP 4 constructor
    {
    }

    public function find(Foo $foo = null, $needle)   // implicit nullable + optional before required
    {
        $str = 'abc';
        $first = $str{0};                              // curly brace offset
        $x = $a ? $b : $c ? $d : $e;                   // nested ternary
        if (is_integer($needle) || is_double($needle)) {   // 8.6 deprecated aliases
            return (integer) $needle;                  // non-canonical cast (8.5)
        }
        $out = `ls -la`;                               // backticks (8.5)
        $s = "Hello ${str}";                           // ${} interpolation (8.2)
        return utf8_encode($str) . implode($parts, ',');   // utf8_encode (8.2), implode order (8.0)
    }

    public function loop(array $list)
    {
        while (list($k, $v) = each($list)) {          // each() removed
            echo $k, $v;
        }
        switch ($k) {
            case 1;                                    // semicolon after case (8.5)
                break;
        }
        $ch = curl_init();
        curl_close($ch);                               // no-op (8.5)
        $f = create_function('$a', 'return $a;');      // removed
        define('FOO', 1, true);                        // case-insensitive constant
        return money_format('%i', 1.0);                // removed
    }
}

// Things that must NOT be touched (only modernization would change them):
function modern_candidates($haystack)
{
    if (strpos($haystack, 'x') !== false) {     // str_contains candidate - leave alone
        return array(1, 2, 3);                  // long array syntax - leave alone
    }
    return null;
}
