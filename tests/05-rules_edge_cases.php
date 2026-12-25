<?php

require 'vendor/autoload.php';

use PHPUnit\Framework\TestCase;

// The test suite has the other edge cases of these rules
class RulesEdgeCasesTest extends TestCase
{
    public function testListOfDifferentObjectsWithNotList()
    {
        $validator = new Validator\LIVR(array(
            'products' => array('list_of_different_objects' => array('product_type', array(
                'material' => array('product_type' => 'required', 'material_id' => 'positive_integer'),
            ))),
        ));

        $this->assertEquals(array(), $validator->validate(array()), 'Should skip a missing value');
        $this->assertEquals(
            array('products' => ''),
            $validator->validate(array('products' => '')),
            'Should skip an empty value'
        );

        foreach (array('not an array', 10, array('product_type' => 'material')) as $products) {
            $this->assertFalse($validator->validate(array('products' => $products)), 'Should return false');
            $this->assertEquals(array('products' => 'FORMAT_ERROR'), $validator->getErrors(), 'Should return FORMAT_ERROR');
        }
    }

    public function testRegisterDefaultRulesReplacesRules()
    {
        $defaultRules = Validator\LIVR::getDefaultRules();

        Validator\LIVR::registerDefaultRules(array(
            'max_length' => function ($maxLength) use ($defaultRules) {
                $maxLengthRule = call_user_func($defaultRules['max_length'], $maxLength);

                return function ($value) use ($maxLengthRule) {
                    return $maxLengthRule($value) ? 'MY_TOO_LONG' : null;
                };
            },
        ));

        try {
            $validator = new Validator\LIVR(array('phone' => array('max_length' => 10)));
            $this->assertFalse($validator->validate(array('phone' => '123456789123456')), 'Should return false');
            $this->assertEquals(array('phone' => 'MY_TOO_LONG'), $validator->getErrors(), 'Should use the new rule');
        } finally {
            Validator\LIVR::registerDefaultRules(array('max_length' => $defaultRules['max_length']));
        }
    }

    public function testGetFieldRule()
    {
        $validator = new Validator\LIVR(array(
            'name'     => array('required', 'trim', 'to_uc'),
            'no_rules' => array(),
        ));

        $nameRule = $validator->getFieldRule('name');

        $output = null;
        $this->assertNull($nameRule(' ab ', array('name' => ' ab '), $output), 'Should return no error');
        $this->assertSame('AB', $output, 'Should return the output of the last rule');

        $this->assertSame('REQUIRED', $nameRule('', array('name' => ''), $output), 'Should return the error');

        $noRules = $validator->getFieldRule('no_rules');
        $this->assertNull($noRules('x', array('no_rules' => 'x'), $output), 'Should return no error');
        $this->assertNull($output, 'Should return no output for a field without rules');

        // The example from the README
        $validator = new Validator\LIVR(array('tags' => array('my_list_of' => array(array('required', 'to_lc')))));
        $validator->registerRules(array('my_list_of' => function ($rules, $ruleBuilders) {
            $validator = new Validator\LIVR(array('item' => $rules));
            $validateItem = $validator->registerRules($ruleBuilders)->getFieldRule('item');

            return function ($values, $params, &$outputArr) use ($validateItem) {
                $output = array();
                foreach ($values as $value) {
                    $itemOutput = null;
                    $errorCode = $validateItem($value, array('item' => $value), $itemOutput);
                    if ($errorCode) {
                        return $errorCode;
                    }
                    $output[] = $itemOutput;
                }
                $outputArr = $output;
            };
        }));

        $this->assertEquals(array('tags' => array('a', 'b')), $validator->validate(array('tags' => array('A', 'B'))));
        $this->assertFalse($validator->validate(array('tags' => array('A', ''))), 'Should return false');
        $this->assertEquals(array('tags' => 'REQUIRED'), $validator->getErrors(), 'Should return the item error');
    }

    public function testEmptyListsOfRules()
    {
        $validator = new Validator\LIVR(array(
            'no_rules' => array(),
            'list'     => array('list_of' => array()),
        ));

        $this->assertEquals(
            array('list' => array(null, null)),
            $validator->validate(array('no_rules' => 'x', 'list' => array(1, 2))),
            'Should skip fields without rules'
        );
    }

    public function testLikeMatchesTheEndOfTheValue()
    {
        $validator = new Validator\LIVR(array(
            'zip1' => array('like' => '^[0-9]{5}$'),
            'zip2' => array('like' => array('^[0-9]{5}$', 'i')),
            'zip3' => array('like' => '^[0-9]{5}$'),
        ));

        $this->assertFalse(
            $validator->validate(array('zip1' => "12345\n", 'zip2' => "12345\n", 'zip3' => '12345')),
            'Should return false'
        );
        $this->assertEquals(
            array('zip1' => 'WRONG_FORMAT', 'zip2' => 'WRONG_FORMAT'),
            $validator->getErrors(),
            'Should not match $ before a trailing newline'
        );
    }

    public function testLikeInvalidPattern()
    {
        foreach (array('^[1-', array('^[1-', 'i')) as $args) {
            $validator = new Validator\LIVR(array('code' => array('like' => $args)));

            try {
                $validator->prepare();
            } catch (\Exception $e) {
                $this->assertStringContainsString('invalid pattern', $e->getMessage());
                continue;
            }

            $this->fail('Building the validator should fail');
        }
    }

    public function testUrlPortAndHost()
    {
        $validator = new Validator\LIVR(array('url' => 'url'));

        $valid = array(
            'https://example.com:8',
            'https://example.com:00080/path',
            'https://example.com:65535?q=1',
            'https://user:pass@example.com:8080#top',
            'https://user@example.com:80/',
            'http://[::1]:8080/',
            'https://example.com/file.',
        );

        foreach ($valid as $url) {
            $this->assertEquals(array('url' => $url), $validator->validate(array('url' => $url)), "Should accept $url");
        }

        $invalid = array(
            'https://example.com.',
            'https://example.com.:8080',
            'https://user@example.com./path',
            'https://example.com:',
            'https://example.com:/path',
            'https://example.com:8a',
            'https://example.com:+80',
            'https://example.com:8./path',
            'https://example.com:65536',
        );

        foreach ($invalid as $url) {
            $this->assertFalse($validator->validate(array('url' => $url)), "Should reject $url");
            $this->assertEquals(array('url' => 'WRONG_URL'), $validator->getErrors(), "Should reject $url");
        }
    }
}
