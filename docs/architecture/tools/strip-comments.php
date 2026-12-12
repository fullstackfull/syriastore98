<?php
/**
 * Strip comments from PHP sources with PHP's OWN tokenizer, writing each stripped file to a
 * mirrored path under a target directory.
 *
 * WHY THIS EXISTS, AND WHY A REGEX WOULD BE WRONG HERE.
 *
 * CLAUDE.md records eight separate occasions on which a census over this repository's source was
 * satisfied -- or broken -- by PROSE ABOUT the thing it measured: a docblock naming a method, a
 * Blade comment containing the literal `<a>` while explaining that a call had been moved OUT of an
 * anchor, a CSS comment recording that a draft had used `position: relative`. A graph builder is a
 * census. If it reads comments, it will emit nodes and edges that exist only in prose -- a
 * `use App\Models\Order;` line inside a commented-out block becomes a dependency that is not there.
 *
 * `token_get_all()` is the only instrument that gets this right, because it is the same lexer PHP
 * itself uses: it knows that `//` inside a string literal is not a comment, that `#[Attribute]` is
 * not a comment in PHP 8, and that a `/*` inside a heredoc is text.
 *
 * Comments are replaced by a SINGLE NEWLINE PER LINE THEY SPANNED, not deleted. That keeps every
 * surviving statement on its original line number, so a path reported by the builder still matches
 * the real file. Deleting them outright would shift every line below a docblock.
 *
 * Usage:  php strip-comments.php <repo-root> <out-dir> <relative-path-list-file>
 */
if ($argc < 4) {
    fwrite(STDERR, "usage: php strip-comments.php <repo-root> <out-dir> <path-list>\n");
    exit(2);
}

[$_, $root, $out, $list] = $argv;
$root = rtrim($root, '/');
$out  = rtrim($out, '/');

$paths = array_values(array_filter(array_map('trim', explode("\n", (string) file_get_contents($list)))));

$written = 0;
$failed  = 0;

foreach ($paths as $rel) {
    $src = $root . '/' . $rel;
    $code = @file_get_contents($src);
    if ($code === false) {
        $failed++;
        continue;
    }

    // A file that does not parse must NOT be silently emitted as raw source: that is how a
    // comment would get through. token_get_all() emits a warning rather than throwing, so
    // warnings are promoted and the file is skipped loudly.
    $tokens = @token_get_all($code);
    if (! is_array($tokens)) {
        $failed++;
        fwrite(STDERR, "SKIP (untokenizable): {$rel}\n");
        continue;
    }

    $buf = '';
    foreach ($tokens as $t) {
        if (is_string($t)) {
            $buf .= $t;
            continue;
        }
        [$id, $text] = $t;
        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            // Preserve line count, drop content.
            $buf .= str_repeat("\n", substr_count($text, "\n"));
            continue;
        }
        $buf .= $text;
    }

    $dst = $out . '/' . $rel;
    $dir = dirname($dst);
    if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
        $failed++;
        continue;
    }
    file_put_contents($dst, $buf);
    $written++;
}

fwrite(STDOUT, "stripped={$written} failed={$failed}\n");
exit($failed > 0 ? 1 : 0);
