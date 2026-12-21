<?php

namespace Tests\Unit;

use App\Support\PlainText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Phase 6 — direct verification of the plain-text policy behind
 * `App\Rules\HtmlSanitize`.
 *
 * The rule has no database or HTTP dependency, so it is tested here at the
 * policy level: what is rejected, what is preserved byte-for-byte, and what is
 * deliberately tolerated because output encoding — not input filtering — is
 * the control for it.
 *
 * Nothing in this file may be relaxed to make an endpoint test pass: the rule
 * is the write-path half of the XSS defence verified in the browser.
 */
class PlainTextTest extends TestCase
{
    /**
     * Values that must be rejected: anything that can open a tag or a comment,
     * and every C0 control / DEL character.
     *
     * @return array<string, array{string}>
     */
    public static function rejectedValues(): array
    {
        return [
            'script tag' => ['<script>alert(1)</script>'],
            'img with handler' => ['<img src=x onerror=alert(1)>'],
            'attribute break-out' => ['"><svg onload=alert(1)>'],
            'lone opening bracket' => ['<'],
            'lone closing bracket' => ['>'],
            'empty tag' => ['< >'],
            'double bracket' => ['<<div>>'],
            'html comment' => ['<!-- x -->'],
            'doctype' => ['<!DOCTYPE html>'],
            'tab' => ["\t"],
            'line feed' => ["\n"],
            'carriage return' => ["\r"],
            'nul byte' => ["\x00"],
            'escape' => ["\x1B"],
            'del' => ["\x7F"],
            'crlf header split' => ["Name\r\nX-Injected: 1"],
            'invalid utf-8' => ["\xC3\x28"],
        ];
    }

    #[DataProvider('rejectedValues')]
    public function test_values_that_must_be_rejected(string $value): void
    {
        $this->assertFalse(
            PlainText::isValid($value),
            'PlainText::isValid() must reject the payload.'
        );
    }

    /**
     * Values that must survive untouched. Arabic, English, punctuation,
     * combining marks and emoji are all legitimate names.
     *
     * @return array<string, array{string}>
     */
    public static function preservedValues(): array
    {
        return [
            'english' => ['John Doe'],
            'apostrophe' => ["O'Brien"],
            'hyphen' => ['Jean-Pierre'],
            'punctuation' => ['Maria da Silva.'],
            'arabic' => ['محمد'],
            'arabic with space' => ['اسمي اختبار'],
            'mixed arabic and english' => ['مينا عادل - St. Mary'],
            'combining mark' => ["e\u{0301}"],
            'emoji' => ['مينا 👨‍👩‍👧'],
            'single character' => ['م'],
        ];
    }

    #[DataProvider('preservedValues')]
    public function test_legitimate_text_is_accepted(string $value): void
    {
        // The policy is "validate, never rewrite": the rule only answers
        // true/false and cannot transform the value it accepts, so acceptance
        // is the whole contract. (Laravel's TrimStrings middleware trims
        // surrounding whitespace before validation runs; that is framework
        // behaviour, not this rule.)
        $this->assertTrue(PlainText::isValid($value));
    }

    public function test_url_schemes_without_markup_are_tolerated_by_policy(): void
    {
        // Deliberate, documented decision (App\Support\PlainText): a URL
        // scheme is inert text in a text node, and React escapes every text
        // node. Rejecting arbitrary substrings here would be a false sense of
        // safety and would reject legitimate values. The control for this class
        // of payload is output encoding, verified in the browser.
        $this->assertTrue(PlainText::isValid('javascript:alert(1)'));
        $this->assertTrue(PlainText::isValid('https://example.test/a?b=c'));
    }

    public function test_non_strings_are_not_plain_text(): void
    {
        $this->assertFalse(PlainText::isValid(null));
        $this->assertFalse(PlainText::isValid(123));
        $this->assertFalse(PlainText::isValid(['name']));
        $this->assertFalse(PlainText::isValid(true));
    }

    public function test_empty_string_is_structurally_valid_but_left_to_the_required_rule(): void
    {
        // `required` (not this rule) owns emptiness, so a blank value must not
        // produce a second, confusing error message.
        $this->assertTrue(PlainText::isValid(''));
    }
}
