<?php

namespace Tests\Unit\Livewire;

use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Livewire の部品の `render()` が描画に渡す値の名前と、公開プロパティ（親のものを含む）の名前が重ならないことを確かめる。
 *
 * 重なると、描画では公開プロパティの値が勝ち、`render()` で渡した値は使われない。
 * #676 の U4 で、V2 の関連タブが `ragAvailable` を渡したところ、親の旧の部品の公開プロパティ（既定 false）が勝ち、意味の近さのトグルが常に押せなくなった。
 * 部品の試験は通り、実機で見つかった。
 *
 * 見るのは `view(…, [...])` と `->with([...])` の最上位のキーと、`compact(...)` の名前だけ。
 * 値が `$this->同じ名前` のときは同じ値なので拾わない。それ以外で重なったら、別の名前にする。
 */
class RenderKeyShadowsPublicPropertyTest extends TestCase
{
    /**
     * 意図して残す重なり（`部品のクラス::キー`）。足すときは理由を書く。
     * 2026-12-13 に見つけた 4 件（LedgerDiffViewer、NotificationList、RecordsTable）は直した。
     */
    private const KNOWN = [];

    #[Test]
    public function render_keys_do_not_shadow_public_properties(): void
    {
        $hits = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app/Livewire')));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $class = $this->classOf((string) file_get_contents($file->getPathname()));
            if ($class === null || ! class_exists($class)) {
                continue;
            }
            $rc = new ReflectionClass($class);
            if ($rc->isAbstract() || ! $rc->hasMethod('render')) {
                continue;
            }
            $render = $rc->getMethod('render');
            if ($render->getFileName() !== $rc->getFileName()) {
                continue;
            }

            $props = [];
            foreach ($rc->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
                if (! $p->isStatic()) {
                    $props[$p->getName()] = $p->getDeclaringClass()->getName();
                }
            }

            $lines = array_slice((array) file($render->getFileName()), $render->getStartLine() - 1, $render->getEndLine() - $render->getStartLine() + 1);
            foreach ($this->viewKeys(implode('', $lines)) as $key) {
                if (isset($props[$key]) && ! in_array("{$class}::{$key}", self::KNOWN, true)) {
                    $hits[] = "{$class}::render() の '{$key}' は {$props[$key]} の公開プロパティと重なる";
                }
            }
        }

        $this->assertSame([], $hits, implode("\n", $hits));
    }

    private function classOf(string $src): ?string
    {
        if (! preg_match('/^namespace\s+([^;]+);/m', $src, $ns) || ! preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $src, $cn)) {
            return null;
        }

        return $ns[1].'\\'.$cn[1];
    }

    /**
     * `view(…, [...])`、`->with([...])` の最上位のキーと、`compact(...)` の名前を取り出す。
     *
     * @return list<string>
     */
    private function viewKeys(string $body): array
    {
        $tokens = token_get_all('<?php '.$body);
        $keys = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (! is_array($t) || $t[0] !== T_STRING) {
                continue;
            }
            $name = strtolower($t[1]);
            if (! in_array($name, ['view', 'with', 'compact'], true)) {
                continue;
            }
            $j = $this->nextSignificant($tokens, $i + 1);
            if ($j === null || $tokens[$j] !== '(') {
                continue;
            }

            $paren = 0;
            $bracket = 0;
            for ($k = $j; $k < $count; $k++) {
                $tk = $tokens[$k];
                if ($tk === '(') {
                    $paren++;
                } elseif ($tk === ')') {
                    if (--$paren === 0) {
                        break;
                    }
                } elseif ($tk === '[') {
                    $bracket++;
                } elseif ($tk === ']') {
                    $bracket--;
                } elseif (is_array($tk) && $tk[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $value = trim($tk[1], '\'"');
                    if ($name === 'compact' && $paren === 1 && $bracket === 0) {
                        $keys[] = $value;
                    } elseif ($name !== 'compact' && $paren === 1 && $bracket === 1) {
                        $n = $this->nextSignificant($tokens, $k + 1);
                        if ($n !== null && is_array($tokens[$n]) && $tokens[$n][0] === T_DOUBLE_ARROW && ! $this->passesSameProperty($tokens, $n + 1, $value)) {
                            $keys[] = $value;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /** 値が `$this->同じ名前` だけなら、同じ値を渡しているので重なっても害が無い。 */
    private function passesSameProperty(array $tokens, int $from, string $name): bool
    {
        $a = $this->nextSignificant($tokens, $from);
        $b = $a === null ? null : $this->nextSignificant($tokens, $a + 1);
        $c = $b === null ? null : $this->nextSignificant($tokens, $b + 1);
        $d = $c === null ? null : $this->nextSignificant($tokens, $c + 1);

        return $d !== null
            && is_array($tokens[$a]) && $tokens[$a][1] === '$this'
            && is_array($tokens[$b]) && in_array($tokens[$b][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && is_array($tokens[$c]) && $tokens[$c][1] === $name
            && in_array($tokens[$d], [',', ']'], true);
    }

    private function nextSignificant(array $tokens, int $from): ?int
    {
        for ($i = $from, $n = count($tokens); $i < $n; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }
}
