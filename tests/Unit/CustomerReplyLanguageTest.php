<?php

namespace Tests\Unit;

use App\Domain\Chatbot\Support\CustomerReplyLanguage;
use PHPUnit\Framework\TestCase;

class CustomerReplyLanguageTest extends TestCase
{
    private CustomerReplyLanguage $language;

    protected function setUp(): void
    {
        parent::setUp();
        $this->language = new CustomerReplyLanguage;
    }

    public function test_sinhala_customer_requires_sinhala_script(): void
    {
        $this->assertTrue($this->language->passes('මට හෙඩ්ෆෝන් එකක් ඕන', 'ඔව්, තියෙනවා.', []));
        $this->assertFalse($this->language->passes('මට හෙඩ්ෆෝන් එකක් ඕන', 'Yes, it is in stock.', []));
    }

    public function test_singlish_and_english_require_latin_script(): void
    {
        $this->assertTrue($this->language->passes('headphones thiyenawada?', 'Yes, they are in stock.', []));
        $this->assertTrue($this->language->passes('Do you have headphones?', 'Yes, they are in stock.', []));
        $this->assertFalse($this->language->passes('headphones thiyenawada?', 'ඔව්, තියෙනවා.', []));
    }

    public function test_tamil_is_allowed_only_when_the_customer_writes_tamil(): void
    {
        $this->assertTrue($this->language->passes('ஹெட்ஃபோன் இருக்கா?', 'ஆம், இருக்கு.', []));
        $this->assertFalse($this->language->passes('Do you have headphones?', 'ஆம், இருக்கு.', []));
        $this->assertFalse($this->language->passes('මට හෙඩ්ෆෝන් එකක් ඕන', 'ஆம், இருக்கு.', []));
    }

    public function test_kannada_is_never_allowed(): void
    {
        $this->assertFalse($this->language->passes('Do you have headphones?', 'ಹೌದು, ಇದೆ.', []));
        $this->assertFalse($this->language->passes('ಹೆಡ್‌ಫೋನ್ ಇದೆಯಾ?', 'ಹೌದು, ಇದೆ.', []));
        $this->assertFalse($this->language->passes('ஹெட்ஃபோன் இருக்கா?', 'ಹೌದು, ಇದೆ.', []));
    }

    public function test_catalog_product_names_are_ignored_and_not_rewritten(): void
    {
        $names = ['සෝනි හෙඩ්ෆෝන්', 'Sony WH-CH520'];

        $this->assertTrue($this->language->passes(
            'Do you have the Sony headphones?',
            'Yes, Sony WH-CH520 is in stock.',
            $names,
        ));
        $this->assertTrue($this->language->passes(
            'Do you have headphones?',
            'Yes, සෝනි හෙඩ්ෆෝන් is in stock.',
            $names,
        ));
        $this->assertFalse($this->language->passes(
            'Do you have headphones?',
            'ඔව්, සෝනි හෙඩ්ෆෝන් තියෙනවා.',
            $names,
        ));
    }
}
