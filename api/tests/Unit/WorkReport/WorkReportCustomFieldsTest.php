<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\WorkReport;

use MyInvoice\Service\WorkReport\StoredWorkReportItemColumns;
use MyInvoice\Service\WorkReport\WorkReportCustomFields as Fields;
use MyInvoice\Service\WorkReport\WorkReportDisplayOptions as Display;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class WorkReportCustomFieldsTest extends TestCase
{
    public function testDefinitionsAndValuesRoundTripWithStableKeys(): void
    {
        self::assertNull(Fields::decode(null));
        $definitions = ['custom_text_1' => ['enabled' => true, 'label' => ' Číslo úkolu ']];
        self::assertSame(['custom_text_1' => ['enabled' => true, 'label' => 'Číslo úkolu']], Fields::decode(Fields::encode(Fields::validate($definitions))));
        self::assertNull(Fields::value('  '));
        self::assertSame(str_repeat('ř', 254) . '😀', Fields::value(str_repeat('ř', 254) . '😀'));
        self::assertFalse(Display::resolve()['custom_text_1']);
        self::assertTrue(Display::decode('{"custom_text_1":true,"unknown":true}')['custom_text_1']);
        self::assertArrayNotHasKey('unknown', Display::decode('{"custom_text_1":true,"unknown":true}'));
    }

    public static function invalidDefinitions(): iterable
    {
        yield ['string'];
        yield [[['enabled' => true, 'label' => 'Název']]];
        yield [['custom_text_4' => ['enabled' => false]]];
        yield [['custom_text_1' => ['enabled' => 'true', 'label' => 'Název']]];
        yield [['custom_text_1' => ['enabled' => true, 'label' => ' ']]];
        yield [['custom_text_1' => ['enabled' => true, 'label' => str_repeat('ř', 61)]]];
        yield [['custom_text_1' => ['enabled' => false, 'label' => ['Název']]]];
        yield [['custom_text_1' => ['enabled' => false, 'visible' => true]]];
        yield [['custom_text_1' => ['enabled' => null]]];
        yield [['custom_text_1' => ['enabled' => false, 'label' => null]]];
    }

    #[DataProvider('invalidDefinitions')]
    public function testRejectsInvalidDefinitions(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Fields::validate($value);
    }

    public static function invalidValues(): iterable
    {
        yield [42]; yield [[]]; yield [(object) ['value' => 'text']];
        yield [str_repeat('ř', 255) . '😀'];
    }

    #[DataProvider('invalidValues')]
    public function testRejectsLongAndNonTextValues(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Fields::value($value);
    }

    /** BEZ OPRAVY PADÁ: nahrazení řádků starším klientem ztratí vynechané sloupce. */
    public function testCarryOverMatchesIdsAndPreservesExplicitNull(): void
    {
        $stored = [
            ['id' => 11, 'description' => 'První', 'custom_text_1' => 'Úkol A'],
            ['id' => 12, 'description' => 'Druhý', 'custom_text_1' => 'Úkol B'],
        ];
        $items = StoredWorkReportItemColumns::carryOver([['id' => 12, 'description' => 'Nový popis'], ['id' => 11, 'description' => 'První', 'custom_text_1' => null]], $stored);
        self::assertSame('Úkol B', $items[0]['custom_text_1']);
        self::assertNull($items[1]['custom_text_1']);
        self::assertSame('Úkol A', StoredWorkReportItemColumns::carryOver([['description' => 'První']], $stored)[0]['custom_text_1']);
        foreach ([[['description' => 'Druhý']], [['id' => 99, 'description' => 'První']], [['id' => 11], ['id' => 11]]] as $incoming) {
            foreach (StoredWorkReportItemColumns::carryOver($incoming, $stored) as $row) self::assertArrayNotHasKey('custom_text_1', $row);
        }
    }

    /** BEZ OPRAVY PADÁ: veřejné JSON a proměnné e-mailů propustí skryté hodnoty i popisky. */
    public function testRecipientProjectionRemovesHiddenDefinitionsAndValues(): void
    {
        $report = self::report('visible');
        $report['custom_fields'] = '{"label":"RAW-SNAPSHOT-SENTINEL"}';
        $report['custom_fields_defaults'] = '{"label":"DEFAULTS-SENTINEL"}';
        $report['effective_custom_fields']['custom_text_2'] = ['enabled' => true, 'label' => 'HIDDEN-LABEL-SENTINEL'];
        $report['effective_custom_fields']['custom_text_3'] = ['enabled' => false, 'label' => 'DISABLED-LABEL-SENTINEL'];
        $report['items'][0]['custom_text_2'] = 'HIDDEN-VALUE-SENTINEL';
        $report['items'][0]['custom_text_3'] = 'DISABLED-VALUE-SENTINEL';
        $report['effective_display_options']['custom_text_3'] = true;
        foreach ([Display::forPublic($report), Fields::forRecipient($report)] as $public) {
            $encoded = json_encode($public, JSON_THROW_ON_ERROR);
            foreach (['HIDDEN-', 'DISABLED-', 'RAW-SNAPSHOT-', 'DEFAULTS-'] as $sentinel) self::assertStringNotContainsString($sentinel, $encoded);
            self::assertArrayNotHasKey('custom_fields', $public);
            self::assertArrayNotHasKey('custom_fields_defaults', $public);
            self::assertSame(['custom_text_1'], array_keys($public['effective_custom_fields']));
            self::assertSame('Úkol 42', $public['items'][0]['custom_text_1']);
        }
        self::assertSame('HIDDEN-VALUE-SENTINEL', $report['items'][0]['custom_text_2']);
        self::assertSame($report['items'][0]['rate'], Fields::forRecipient($report)['items'][0]['rate']);
    }

    public function testCustomValuesDoNotChangeBillingFingerprint(): void
    {
        $report = self::report('visible');
        $report['billing_snapshot'] = ['name' => 'Syntetická dohoda', 'currency' => 'CZK', 'fixed_fee' => 1000, 'included_hours' => 2];
        $report['billing_period'] = '2096-03';
        $before = \MyInvoice\Service\WorkReport\WorkReportBilling::calculate($report);
        $report['items'][0]['custom_text_1'] = 'Jiný úkol';
        self::assertSame($before, \MyInvoice\Service\WorkReport\WorkReportBilling::calculate($report));
    }

    public function testAnonymizedDefinitionsKeepTheirShapeAndValidation(): void
    {
        $pseudonymizer = new \MyInvoice\Service\Anonymization\Pseudonymizer('work-report-synthetic-unit-secret');
        $original = 'Zkušební Montáže s.r.o.';
        $pseudonymizer->partyName($original);
        $scrubber = new \MyInvoice\Service\Anonymization\TextScrubber($pseudonymizer);
        $definitions = ['custom_text_1' => ['enabled' => true, 'label' => $original]];
        $anonymized = $scrubber->scrubJson(Fields::encode($definitions));
        self::assertStringNotContainsString($original, $anonymized);
        $decoded = Fields::decode($anonymized);
        self::assertTrue($decoded['custom_text_1']['enabled']);
        self::assertSame(['custom_text_1'], array_keys($decoded));
        self::assertSame(Fields::validate($decoded), $decoded);
        self::assertStringNotContainsString($original, $scrubber->scrub('Kontakt ' . $original));
    }

    public static function scenarios(): iterable
    {
        foreach (['visible', 'hidden', 'disabled', 'renamed'] as $scenario) yield $scenario => [$scenario];
    }

    #[DataProvider('scenarios')]
    public function testCustomFieldHtmlMatchesReviewedFixture(string $scenario): void
    {
        self::assertSame(file_get_contents(__DIR__ . '/../../Fixtures/WorkReport/custom-fields-output/' . $scenario . '.html'), self::renderScenario($scenario));
    }

    public function testHtmlEscapesLabelsAndValues(): void
    {
        $report = self::report('visible');
        $report['effective_custom_fields']['custom_text_1']['label'] = '<img src=x onerror=alert(1)>';
        $report['items'][0]['custom_text_1'] = '<img src=x onerror=alert(1)> {{7*7}}';
        $html = self::render($report);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img', $html);
        self::assertStringContainsString('{{7*7}}', $html);
    }

    public static function renderScenario(string $scenario): string
    {
        return self::render(self::report($scenario));
    }

    private static function report(string $scenario): array
    {
        return ['title' => 'Syntetický výkaz', 'total_hours' => 1.0, 'total_amount' => 1000.0,
            'effective_display_options' => Display::resolve(['custom_text_1' => $scenario !== 'hidden']),
            'effective_custom_fields' => ['custom_text_1' => ['enabled' => $scenario !== 'disabled', 'label' => $scenario === 'renamed' ? 'Původní popisek' : 'Číslo úkolu']],
            'items' => [['description' => 'Syntetická práce', 'work_date' => null, 'hours' => 1.0, 'duration_minutes' => null,
                'rate' => 1000.0, 'total_amount' => 1000.0, 'custom_text_1' => 'Úkol 42']],
        ];
    }

    private static function render(array $report): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates/invoice'), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', static fn (string $cs, string $en): string => $cs));
        return $twig->render('work_report_items.twig', ['work_report' => $report, 'invoice' => ['currency' => 'CZK'], 'date_format' => 'j. n. Y', 'decimal_sep' => ',', 'thousand_sep' => ' ']);
    }
}
