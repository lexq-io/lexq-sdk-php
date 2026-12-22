<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Decimal;
use LexQ\Decision;
use LexQ\ExecuteResult;
use LexQ\Internal\Contract;
use LexQ\Reason;
use LexQ\Source;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\FakeLexQ;
use PHPUnit\Framework\Attributes\DataProvider;

/** @phpstan-import-type Respond from FakeLexQ */
final class AnswerTest extends CallTestCase
{
    /**
     * The single-group response that the Execution API reference shows
     * (https://docs.lexq.io/api/execution.md, "Response"), as the reference writes it.
     */
    private const string DOCUMENTED = <<<'JSON'
        {
          "result": "SUCCESS",
          "data": {
            "traceId": "2e31f2b8-...",
            "executedAt": "2026-04-27T09:44:10.512384Z",
            "totalProcessingTimeMs": 3,
            "inputFacts": {
              "userId": "user_abc",
              "paymentAmount": 150000,
              "customerTier": "VIP"
            },
            "inputContexts": {
              "channel": "mobile-app"
            },
            "mutatedFacts": {
              "paymentAmount": 135000
            },
            "generatedVariables": {
              "paymentAmount__delta": -15000
            },
            "executionTraces": [
              {
                "policyGroupId": "01f2b274-...",
                "policyVersionId": "a6062090-...",
                "ruleId": "3b16ced1-...",
                "ruleName": "VIP 10% Discount",
                "matched": true,
                "matchExpression": "(customerTier == 'VIP') && (paymentAmount >= 100000)",
                "generatedActions": [
                  {
                    "type": "MUTATE_FACT",
                    "parameters": { "method": "PERCENTAGE", "operand": 10, "operator": "SUB", "targetVar": "paymentAmount" }
                  }
                ]
              }
            ],
            "decisionTraces": [
              {
                "ruleId": "3b16ced1-...",
                "ruleName": "VIP 10% Discount",
                "policyGroupId": "01f2b274-...",
                "policyVersionId": "a6062090-...",
                "status": "SELECTED",
                "reasonCode": "FINAL_WINNER",
                "reasonDetail": null
              }
            ]
          }
        }
        JSON;

    /** The data that a decision cannot do without. */
    private const string REQUIRED = '"traceId":"t","executedAt":"now","totalProcessingTimeMs":1';

    /**
     * Makes one attempt that gets the answer.
     *
     * @param Respond $answer
     *
     * @return ExecuteResult<string>
     */
    private function answered(\Closure $answer): ExecuteResult
    {
        return self::call($this->connect([$answer], ['retries' => false]));
    }

    /** Returns the decision that comes of this data. */
    private function decided(string $data): Decision
    {
        $result = $this->answered(FakeLexQ::raw(299, '{"result":"SUCCESS","data":{' . $data . '}}'));
        self::assertNotNull($result->decision, (string) $result->error?->getMessage());
        return $result->decision;
    }

    public function testADecisionHoldsEveryFieldLexQSent(): void
    {
        $result = $this->answered(FakeLexQ::raw(200, self::DOCUMENTED));
        self::assertSame(Source::LexQ, $result->source);
        self::assertNull($result->error);
        $ids = ['policyGroupId' => '01f2b274-...', 'policyVersionId' => 'a6062090-...', 'ruleId' => '3b16ced1-...', 'ruleName' => 'VIP 10% Discount'];
        $data = [
            'traceId' => '2e31f2b8-...',
            'executedAt' => '2026-04-27T09:44:10.512384Z',
            'totalProcessingTimeMs' => 3,
            'inputFacts' => ['userId' => 'user_abc', 'paymentAmount' => new Decimal('150000'), 'customerTier' => 'VIP'],
            'inputContexts' => ['channel' => 'mobile-app'],
            'mutatedFacts' => ['paymentAmount' => new Decimal('135000')],
            'generatedVariables' => ['paymentAmount__delta' => new Decimal('-15000')],
            'executionTraces' => [$ids + [
                'matched' => true,
                'matchExpression' => "(customerTier == 'VIP') && (paymentAmount >= 100000)",
                'generatedActions' => [[
                    'type' => 'MUTATE_FACT',
                    'parameters' => ['method' => 'PERCENTAGE', 'operand' => new Decimal('10'), 'operator' => 'SUB', 'targetVar' => 'paymentAmount'],
                ]],
            ]],
            'decisionTraces' => [$ids + ['status' => 'SELECTED', 'reasonCode' => 'FINAL_WINNER', 'reasonDetail' => null]],
        ];
        // The order of the fields differs, and assertEquals takes no notice of it.
        self::assertEquals(new Decision(...$data, data: $data), $result->decision);
        self::assertSame(3, $result->decision?->totalProcessingTimeMs);
        self::assertSame(3, $result->decision->data['totalProcessingTimeMs']);
        self::assertSame(array_keys($data), array_keys($result->decision->data));
    }

    public function testWhatLexQLeavesOutOrSendsAsNullIsEmpty(): void
    {
        $names = ['inputFacts', 'inputContexts', 'mutatedFacts', 'generatedVariables', 'executionTraces', 'decisionTraces'];
        foreach (['', ',"' . implode('":null,"', $names) . '":null'] as $rest) {
            $decision = $this->decided(self::REQUIRED . $rest);
            self::assertSame([[], [], [], [], [], []], [
                $decision->inputFacts, $decision->inputContexts, $decision->mutatedFacts, $decision->generatedVariables,
                $decision->executionTraces, $decision->decisionTraces,
            ]);
        }
    }

    public function testTheLayersAreNotMerged(): void
    {
        $decision = $this->decided(self::REQUIRED . ',"inputFacts":{"amount":100},"mutatedFacts":{"amount":90},"generatedVariables":{"isBlocked":true,"blockReason":"Too large."}');
        self::assertEquals(['amount' => new Decimal('100')], $decision->inputFacts);
        self::assertEquals(['amount' => new Decimal('90')], $decision->mutatedFacts);
        self::assertSame(['isBlocked' => true, 'blockReason' => 'Too large.'], $decision->generatedVariables);
    }

    public function testAFieldThatLexQAddsLaterReachesTheCaller(): void
    {
        $later = $this->decided(self::REQUIRED . ',"later":{"a":[1.50]},"source":"other"')->data;
        self::assertEquals(['a' => [new Decimal('1.50')]], $later['later']);
        self::assertSame('other', $later['source']);
    }

    public function testNullAndUnknownValuesOfAnEnumArrive(): void
    {
        $decision = $this->decided(self::REQUIRED . ',"decisionTraces":[{"status":null},{"status":"LATER"}]');
        self::assertSame([['status' => null], ['status' => 'LATER']], $decision->decisionTraces);
    }

    public function testTheNumbersInATraceKeepTheirDigitsAndScale(): void
    {
        $decision = $this->decided(self::REQUIRED . ',"executionTraces":[{"generatedActions":[{"parameters":{"operand":1.50}}]}],"decisionTraces":[{"later":12345678901234567890.10}]');
        $actions = $decision->executionTraces[0]['generatedActions'];
        self::assertSame('[{"parameters":{"operand":"1.50"}}]', json_encode($actions));
        self::assertSame('[{"later":"12345678901234567890.10"}]', json_encode($decision->decisionTraces));
        self::assertEquals([['later' => new Decimal('12345678901234567890.10')]], $decision->decisionTraces);
    }

    public function testKeysThatMeanSomethingToPHPStayOrdinaryKeys(): void
    {
        $decision = $this->decided(self::REQUIRED . ',"inputFacts":{"this":1,"@class":"stdClass","__construct":2,"__PHP_Incomplete_Class_Name":"A","\u0000*\u0000a":3,"":4,"GLOBALS":5}');
        self::assertSame(['this', '@class', '__construct', '__PHP_Incomplete_Class_Name', "\0*\0a", '', 'GLOBALS'], array_keys($decision->inputFacts));
        self::assertSame('stdClass', $decision->inputFacts['@class']);
    }

    #[DataProvider('processingTimes')]
    public function testTheProcessingTimeIsAWholeNumber(string $written, ?int $value): void
    {
        $result = $this->answered(FakeLexQ::raw(200, '{"result":"SUCCESS","data":{"traceId":"t","executedAt":"now","totalProcessingTimeMs":' . $written . '}}'));
        self::assertSame($value, $result->decision?->totalProcessingTimeMs);
        if ($value === null) {
            $problem = 'a decision whose totalProcessingTimeMs is not a whole number that fits in 64 bits';
            self::assertSame("LexQ answered 200 with result SUCCESS but $problem", self::error($result)->getMessage());
        }
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function processingTimes(): iterable
    {
        foreach ([
            '0' => 0, '-0' => 0, '0.00' => 0, '0e999999999' => 0, '3' => 3, '3.0' => 3, '3.00e0' => 3, '3e2' => 300, '3E+2' => 300,
            '300e-2' => 3, '0.003e3' => 3, '-12.50e1' => -125, '9223372036854775807' => PHP_INT_MAX, '-9223372036854775808' => PHP_INT_MIN,
            '9.223372036854775807e18' => PHP_INT_MAX, '1000000000000000000' => 10 ** 18, '0.0000000000000000000000001e25' => 1,
            '0.5' => null, '1e-1' => null, '12.34e1' => null, '9223372036854775808' => null, '-9223372036854775809' => null, '1e19' => null,
            '1e999999999' => null, '1e-999999999' => null, '1e99999999999999999999' => null, '1e-99999999999999999999' => null,
        ] as $written => $value) {
            yield (string) $written => [(string) $written, $value];
        }
        yield '1 and 5,000 zeros, with the exponent -5000' => ['1' . str_repeat('0', 5000) . 'e-5000', 1];
    }

    #[DataProvider('notDecisions')]
    public function testAnswersThatAreNotDecisions(int $status, string $body, string $message, ?string $code = null, ?string $traceId = null): void
    {
        $result = $this->answered(FakeLexQ::raw($status, $body));
        self::assertSame(Source::Fallback, $result->source);
        $error = self::error($result);
        self::assertSame("LexQ answered $status$message", $error->getMessage());
        self::assertSame([Reason::Response, $status, $code, $traceId], [$error->reason, $error->status, $error->errorCode, $error->traceId]);
        self::assertSame([$status, $code], [$error->attempts[0]->status, $error->attempts[0]->errorCode]);
        self::assertNull($error->getPrevious());
    }

    /** @return iterable<string, array{0: int, 1: string, 2: string, 3?: ?string, 4?: ?string}> */
    public static function notDecisions(): iterable
    {
        $redirect = ', a redirect, which the client does not follow';
        $only2xx = ' with result SUCCESS, which only a 2xx status can carry';
        $incomplete = ' with result SUCCESS but a decision ';
        $decision = static fn(string $data): string => '{"result":"SUCCESS","data":{' . $data . '}}';
        $nested = static fn(int $levels): string => str_repeat('[', $levels) . str_repeat(']', $levels);
        $most = Contract::MAX_RESPONSE_BYTES;

        yield 'an error' => [400, '{"result":"ERROR","errorCode":"P-015","message":"Missing fact: tier","data":{"traceId":"trace_2-A"}}', ' P-015: Missing fact: tier', 'P-015', 'trace_2-A'];
        yield 'an error on a 200' => [200, '{"result":"ERROR","errorCode":"P-015","message":"m"}', ' P-015 without result SUCCESS: m', 'P-015'];
        yield 'a 401 without a body' => [401, '', ' with a body that is not JSON'];
        yield 'a redirect' => [302, '', $redirect];
        yield 'a redirect with a code and a trace ID' => [307, '{"result":"ERROR","errorCode":"X-1","message":"m","data":{"traceId":"t"}}', " X-1$redirect: m", 'X-1', 't'];
        yield 'a redirect with a decision' => [307, FakeLexQ::DECISION, $redirect];
        yield 'a decision on a 404' => [404, FakeLexQ::DECISION, $only2xx];
        yield 'a decision on a 500' => [500, FakeLexQ::DECISION, $only2xx];
        yield 'HTML' => [502, '<html>secret</html>', ' with a body that is not JSON'];
        yield 'a list' => [200, '[]', ' with JSON that is not an object'];
        yield 'a text' => [200, '"SUCCESS"', ' with JSON that is not an object'];
        yield 'a result other than SUCCESS' => [200, '{"result":"success","data":{}}', ' without result SUCCESS'];
        yield 'no result' => [500, '{"timestamp":1}', ''];
        yield 'a code and a message without a result' => [500, '{"errorCode":"X-1","message":"m"}', ' X-1: m', 'X-1'];
        yield 'a trace ID without a result' => [500, '{"data":{"traceId":"t"}}', ''];
        yield 'a trace ID under another key' => [400, '{"result":"ERROR","traceId":"t"}', ''];
        yield 'a trace ID beside SUCCESS' => [400, '{"result":"SUCCESS","data":{"traceId":"t"}}', $only2xx];
        yield 'a success without data' => [200, '{"result":"SUCCESS"}', ' with result SUCCESS but no data'];
        yield 'a success with data that is a list' => [200, '{"result":"SUCCESS","data":[]}', ' with result SUCCESS but no data'];
        yield 'a success with data that is a text' => [200, '{"result":"SUCCESS","data":"t"}', ' with result SUCCESS but no data'];
        yield 'no traceId' => [200, $decision('"executedAt":"now"'), $incomplete . 'without a traceId'];
        yield 'an empty traceId' => [200, $decision('"traceId":""'), $incomplete . 'without a traceId'];
        yield 'a traceId that is a number' => [200, $decision('"traceId":7'), $incomplete . 'without a traceId'];
        yield 'no executedAt' => [200, $decision('"traceId":"t"'), $incomplete . 'without executedAt'];
        yield 'an empty executedAt' => [200, $decision('"traceId":"t","executedAt":""'), $incomplete . 'without executedAt'];
        yield 'no processing time' => [200, $decision('"traceId":"t","executedAt":"now"'), $incomplete . 'whose totalProcessingTimeMs is not a number'];
        yield 'a processing time that is a text' => [200, $decision('"traceId":"t","executedAt":"now","totalProcessingTimeMs":"1"'), $incomplete . 'whose totalProcessingTimeMs is not a number'];
        foreach (['inputFacts', 'inputContexts', 'mutatedFacts', 'generatedVariables'] as $name) {
            foreach (['a list' => '[]', 'a text' => '"x"', 'false' => 'false'] as $kind => $value) {
                yield "$name that is $kind" => [200, $decision(self::REQUIRED . ",\"$name\":$value"), "{$incomplete}whose $name is not an object"];
            }
        }
        foreach (['executionTraces', 'decisionTraces'] as $name) {
            foreach (['an object' => '{}', 'a list of numbers' => '[1]', 'a list of lists' => '[{},[]]', 'a text' => '"x"'] as $kind => $value) {
                yield "$name that is $kind" => [200, $decision(self::REQUIRED . ",\"$name\":$value"), "{$incomplete}whose $name is not a list of objects"];
            }
        }
        yield 'a code under another key' => [400, '{"result":"ERROR","code":"P-015","message":"m"}', ': m'];
        yield 'a code of another form' => [400, '{"result":"ERROR","errorCode":"P 015","message":"m"}', ': m'];
        yield 'a code that ends in a line break' => [400, '{"result":"ERROR","errorCode":"P-015\n"}', ''];
        yield 'an empty code' => [400, '{"result":"ERROR","errorCode":""}', ''];
        yield 'a code that is a number' => [400, '{"result":"ERROR","errorCode":15}', ''];
        yield 'a code that is too long' => [400, '{"result":"ERROR","errorCode":"' . str_repeat('A', 33) . '"}', ''];
        yield 'the longest code and trace ID' => [400, '{"result":"ERROR","errorCode":"' . str_repeat('A', 32) . '","data":{"traceId":"' . str_repeat('b', 64) . '"}}', ' ' . str_repeat('A', 32), str_repeat('A', 32), str_repeat('b', 64)];
        yield 'a trace ID that is too long' => [400, '{"result":"ERROR","data":{"traceId":"' . str_repeat('b', 65) . '"}}', ''];
        yield 'a trace ID that would break a line' => [400, '{"result":"ERROR","data":{"traceId":"a\nb"}}', ''];
        yield 'a message of several lines' => [400, '{"result":"ERROR","message":" \u2003a\n\r\u202eb\u2028 "}', ': a b'];
        yield 'a message that is too long' => [400, '{"result":"ERROR","message":"' . str_repeat('a', 1001) . '"}', ': ' . str_repeat('a', 1000) . '...'];
        yield 'a message that is not a text' => [400, '{"result":"ERROR","message":{"a":"secret"}}', ''];
        yield 'a body at the nesting limit' => [200, '{"a":' . $nested(63) . '}', ' without result SUCCESS'];
        yield 'a body past the nesting limit' => [200, '{"a":' . $nested(64) . '}', ' with a body nested deeper than 64 levels'];
        yield 'a number at the length limit' => [200, '{"a":' . str_repeat('1', 10_000) . '}', ' without result SUCCESS'];
        yield 'a number past the length limit' => [200, '{"a":-' . str_repeat('1', 10_000) . '}', ' with a number longer than 10000 characters'];
        yield 'a body at the size limit' => [200, '{}' . str_repeat(' ', $most - 2), ' without result SUCCESS'];
    }

    public function testAsATextAndInDumpsAResultShowsNoFact(): void
    {
        $decided = $this->answered(FakeLexQ::raw(200, '{"result":"SUCCESS","data":{"traceId":"t\n1","executedAt":"now","totalProcessingTimeMs":1,"inputFacts":{"a":"secret"}}}'));
        $failed = $this->connect([FakeLexQ::fails(400, 'P-015')])->execute('g', [], static fn(): string => 'secret');
        self::assertSame('LexQ\ExecuteResult(source: lexq, decision: LexQ\Decision(traceId: "t\u000a1"))', (string) $decided);
        self::assertSame('LexQ\ExecuteResult(source: fallback, reason: response)', (string) $failed);
        self::assertSame('LexQ\ExecuteResult(source: fallback)', (string) new ExecuteResult(Source::Fallback, value: 'secret'));
        foreach ([$decided, $decided->decision, $failed] as $value) {
            self::assertStringNotContainsString('secret', print_r($value, true));
            ob_start();
            var_dump($value);
            self::assertStringNotContainsString('secret', (string) ob_get_clean());
        }
        self::assertStringContainsString("[traceId] => t\n1", print_r($decided, true));
        self::assertStringContainsString('[reason] => response', print_r($failed, true));
    }

    public function testADecisionCanBeStoredAsJSONAndSerialized(): void
    {
        $result = $this->answered(FakeLexQ::raw(200, self::DOCUMENTED));
        $stored = json_decode(json_encode($result->decision, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);
        self::assertSame(['paymentAmount' => '135000'], $stored['mutatedFacts']);
        self::assertEquals($result, unserialize(serialize($result)));
    }
}
