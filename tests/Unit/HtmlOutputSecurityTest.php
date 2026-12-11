<?php

use App\Rules\Base64Mime;
use App\Support\HtmlSanitizer;

test('html sanitizer preserves basic formatting and removes executable markup', function () {
    $html = HtmlSanitizer::sanitize(
        '<p><b>Bold</b><br><script>alert(1)</script><a href="java&#x73;cript:alert(1)" onclick="alert(1)">bad</a><a href="https://example.test" data-x="1">good</a></p>'
    );

    expect($html)
        ->toContain('<p><b>Bold</b><br>')
        ->toContain('<a>bad</a>')
        ->toContain('<a href="https://example.test">good</a>')
        ->not->toContain('<script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:');
});

test('html sanitizer keeps legacy line break markup', function () {
    expect(HtmlSanitizer::sanitize('first</br>second'))->toBe('first<br>second');
});

test('html sanitizer is idempotent across nested unknown elements', function () {
    $html = HtmlSanitizer::sanitize('<section><div><i>Safe</i><script>alert(1)</script></div></section>');

    expect($html)
        ->toBe(HtmlSanitizer::sanitize($html))
        ->toContain('<i>Safe</i>')
        ->not->toContain('<script');
});

test('html sanitizer preserves editor formatting and address boundaries', function () {
    $html = HtmlSanitizer::sanitize(
        '<h3><strong>Company</strong></h3><p>Street</p><em>Note</em><s>Old</s><ul><li>Item</li></ul>'
    );

    expect($html)
        ->toContain('<h3><strong>Company</strong></h3>')
        ->toContain('<em>Note</em>')
        ->toContain('<s>Old</s>')
        ->toContain('<ul><li>Item</li></ul>');
});

test('html sanitizer preserves h1 and h2 headings without attributes', function () {
    $html = HtmlSanitizer::sanitize('<h1 class="x" onclick="alert(1)">Title</h1><h2>Section</h2><p>Body</p>');

    expect($html)
        ->toContain('<h1>Title</h1>')
        ->toContain('<h2>Section</h2>')
        ->not->toContain('onclick')
        ->not->toContain('class=');
});

test('html sanitizer preserves code block structure and whitespace', function () {
    $html = HtmlSanitizer::sanitize('<pre class="x"><code>Account: 123'."\n".'Reference: 456</code></pre>');

    expect($html)
        ->toContain('<pre><code>')
        ->toContain("Account: 123\nReference: 456")
        ->not->toContain('class=');
});

test('base64 mime validates decoded bytes rather than encoded length', function () {
    $rule = new Base64Mime(['gif']);
    $valid = json_encode([
        'data' => 'data:image/gif;base64,'.base64_encode('GIF89a'.str_repeat('x', 1024)),
    ], JSON_THROW_ON_ERROR);
    $oversized = json_encode([
        'data' => 'data:image/gif;base64,'.base64_encode('GIF89a'.str_repeat('x', 20_480_000)),
    ], JSON_THROW_ON_ERROR);

    expect($rule->passes('avatar', $valid))->toBeTrue()
        ->and($rule->passes('avatar', $oversized))->toBeFalse();
});
