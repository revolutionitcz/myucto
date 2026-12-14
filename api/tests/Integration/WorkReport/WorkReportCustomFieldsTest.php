<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\WorkReport;

use MyInvoice\Action\Auth\MeAction;
use MyInvoice\Action\Settings\ClientBrandingSettingsAction;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Action\WorkReport\SaveWorkReportAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\WorkReportRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Mail\ApprovalEmailVarsBuilder;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\WorkReport\WorkReportDisplayOptions;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class WorkReportCustomFieldsTest extends TestCase
{
    use IsolatedSupplierTrait;

    private $container;
    private \PDO $pdo;
    private WorkReportRepository $reports;
    private int $supplier;
    private int $currency;
    private int $client;
    private int $user;
    private array $invoices = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $this->reports = $this->container->get(WorkReportRepository::class);
        $this->supplier = $this->createIsolatedSupplier($this->pdo, (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->pdo->prepare('UPDATE supplier SET work_report_custom_fields = NULL, work_report_display_options = NULL WHERE id = ?')->execute([$this->supplier]);
        $this->user = (int) $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
            VALUES (?, 'CZK', 'CZK', 'Kč', 'Česká koruna', 'Czech Koruna', 2, 1, 1)")->execute([$this->supplier]);
        $this->currency = (int) $this->pdo->lastInsertId();
        $country = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $this->pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
            VALUES (?, 'Syntetický odběratel', 'Testovací 1', 'Testov', '10000', ?, 'vykaz@example.invalid', ?)")
            ->execute([$this->supplier, $country, $this->currency]);
        $this->client = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        foreach (array_reverse($this->invoices) as $id) $this->pdo->prepare('DELETE FROM invoices WHERE id = ? AND supplier_id = ?')->execute([$id, $this->supplier]);
        if (isset($this->client)) $this->pdo->prepare('DELETE FROM clients WHERE id = ? AND supplier_id = ?')->execute([$this->client, $this->supplier]);
        if (isset($this->currency)) $this->pdo->prepare('DELETE FROM currencies WHERE id = ? AND supplier_id = ?')->execute([$this->currency, $this->supplier]);
        if (isset($this->supplier)) $this->pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$this->supplier]);
    }

    private function request(string $method = 'PUT')
    {
        return (new ServerRequestFactory())->createServerRequest($method, '/api/settings/supplier')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->user, 'role' => 'admin', 'is_superadmin' => true])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
    }

    private function invoice(string $status = 'draft'): int
    {
        $this->pdo->prepare("INSERT INTO invoices (supplier_id, client_id, issue_date, tax_date, due_date, currency_id, created_by, status, invoice_type)
            VALUES (?, ?, '2096-03-10', '2096-03-10', '2096-03-24', ?, ?, ?, 'invoice')")
            ->execute([$this->supplier, $this->client, $this->currency, $this->user, $status]);
        return $this->invoices[] = (int) $this->pdo->lastInsertId();
    }

    private function save(int $id, array $body, bool $force = false, ?EffectiveRole $role = null): array
    {
        $request = $this->request()->withParsedBody($body)->withQueryParams($force ? ['force' => '1'] : []);
        if ($role !== null) $request = $request->withAttribute('auth.effective_role', $role);
        $response = $this->container->get(SaveWorkReportAction::class)($request, new Response(), ['id' => $id]);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }

    private function settings(array $body): array
    {
        $response = $this->container->get(SettingsAction::class)->updateSupplier($this->request()->withParsedBody($body), new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function row(string $description = 'Syntetická práce'): array
    {
        return ['description' => $description, 'hours' => 1.0, 'rate' => 1000.0, 'work_date' => '2096-03-02'];
    }

    /** BEZ OPRAVY PADÁ: PUT staršího klienta smaže vlastní pole, nebo ho při smazání přesune na jiný řádek. */
    public function testOmittedFieldsSurvivePartialAndLegacyUpdates(): void
    {
        $id = $this->invoice();
        [$status, $report] = $this->save($id, ['title' => 'Syntetický výkaz', 'items' => [
            $this->row('První') + ['custom_text_1' => 'A', 'custom_text_2' => 'Skryté'],
            $this->row('Druhý') + ['custom_text_1' => 'B'],
        ]]);
        self::assertSame(200, $status);
        $beforeAmount = $report['total_amount'];
        [$status, $report] = $this->save($id, ['items' => [$this->row('První'), $this->row('Druhý')]]);
        self::assertSame(200, $status);
        self::assertSame('A', $report['items'][0]['custom_text_1']);
        $ids = array_column($report['items'], 'id');
        [$status, $report] = $this->save($id, ['items' => [$this->row('Druhý') + ['id' => $ids[1]], $this->row('První') + ['id' => $ids[0]]]]);
        self::assertSame(['B', 'A'], array_column($report['items'], 'custom_text_1'));
        self::assertSame($beforeAmount, $report['total_amount']);
        [$status, $report] = $this->save($id, ['title' => 'Přejmenovaný výkaz']);
        self::assertSame(['B', 'A'], array_column($report['items'], 'custom_text_1'));
        [$status, $report] = $this->save($id, ['items' => [$this->row('První')]]);
        self::assertNull($report['items'][0]['custom_text_1'], 'Bez id nesmí po smazání hodnota přeskočit na jiný popis.');
    }

    public function testExplicitNullAndWhitespaceClearValuesAndBatchReadMatches(): void
    {
        $id = $this->invoice();
        [, $report] = $this->save($id, ['title' => 'Výkaz', 'items' => [$this->row() + ['custom_text_1' => 'A', 'custom_text_2' => 'B']]]);
        [, $report] = $this->save($id, ['items' => [$this->row() + ['id' => $report['items'][0]['id'], 'custom_text_1' => null, 'custom_text_2' => '  ']]]);
        foreach (['custom_text_1', 'custom_text_2', 'custom_text_3'] as $key) self::assertNull($report['items'][0][$key]);
        self::assertEquals($this->reports->findByInvoice($id, $this->supplier), $this->reports->findByInvoiceIds([$id], $this->supplier)[$id]);
        self::assertNull($this->reports->findByInvoice($id, $this->supplier + 1000000));
    }

    public static function invalidValues(): iterable
    {
        yield [str_repeat('ř', 255) . '😀']; yield [123]; yield [[]];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValuesReturnValidationErrorWithoutSaving(mixed $value): void
    {
        $id = $this->invoice();
        [$status, $body] = $this->save($id, ['title' => 'Výkaz', 'items' => [$this->row() + ['custom_text_1' => $value]]]);
        self::assertSame(400, $status);
        self::assertSame('validation_failed', $body['error']['code']);
        self::assertArrayNotHasKey('fields', $body);
        self::assertNull($this->reports->findByInvoice($id, $this->supplier));
    }

    public function testUnicodeLimitAndDisabledFieldWriteAreAccepted(): void
    {
        $id = $this->invoice();
        $value = str_repeat('ř', 254) . '😀';
        [$status, $body] = $this->save($id, ['title' => 'Výkaz', 'items' => [$this->row() + ['custom_text_1' => $value]]]);
        self::assertSame(200, $status);
        self::assertSame($value, $body['items'][0]['custom_text_1']);
        self::assertArrayNotHasKey('custom_text_1', WorkReportDisplayOptions::forPublic($body)['items'][0]);
    }

    /** BEZ OPRAVY PADÁ: změna definic přepíše historické popisky a chybějící klíče starší výjimky. */
    public function testIssuedSnapshotsAndLegacyDisplayOverridesSurviveDefinitionChanges(): void
    {
        $definition = ['custom_text_1' => ['enabled' => true, 'label' => 'Původní popisek']];
        $this->settings(['work_report_custom_fields' => $definition, 'work_report_display_options' => ['custom_text_1' => true]]);
        $issued = $this->invoice('issued');
        $draft = $this->invoice();
        foreach ([$issued, $draft] as $id) $this->reports->save($id, $this->supplier, null, 'Výkaz', [$this->row() + ['custom_text_1' => 'Úkol 42']]);
        $this->reports->saveDisplayOptions($issued, ['compact' => false, 'date' => true, 'hours' => true, 'rate' => true, 'amount' => true], $this->supplier);
        $this->settings(['work_report_custom_fields' => ['custom_text_1' => ['enabled' => false, 'label' => 'Nový popisek']]]);
        $old = $this->reports->findByInvoice($issued, $this->supplier);
        self::assertSame($definition, $old['effective_custom_fields']);
        self::assertTrue($old['effective_display_options']['custom_text_1']);
        self::assertArrayNotHasKey('custom_fields', $old);
        self::assertSame('Nový popisek', $this->reports->findByInvoice($draft, $this->supplier)['effective_custom_fields']['custom_text_1']['label']);
        $this->settings(['work_report_custom_fields' => ['custom_text_1' => ['enabled' => true, 'label' => 'Obnovený popisek']]]);
        self::assertSame('Úkol 42', $this->reports->findByInvoice($draft, $this->supplier)['items'][0]['custom_text_1']);
        self::assertSame($definition, $this->reports->findByInvoice($issued, $this->supplier)['effective_custom_fields']);
    }

    public function testFirstEnableDoesNotExposeLegacyIssuedReport(): void
    {
        $id = $this->invoice('issued');
        $this->reports->save($id, $this->supplier, null, 'Výkaz', [$this->row() + ['custom_text_1' => 'Starší hodnota']]);
        $this->reports->saveDisplayOptions($id, ['date' => true, 'hours' => true, 'rate' => true, 'amount' => true, 'compact' => false], $this->supplier);
        $this->settings(['work_report_custom_fields' => ['custom_text_1' => ['enabled' => true, 'label' => 'Nové pole']], 'work_report_display_options' => ['custom_text_1' => true]]);
        $report = $this->reports->findByInvoice($id, $this->supplier);
        self::assertNull($report['effective_custom_fields']);
        self::assertFalse($report['effective_display_options']['custom_text_1']);
        self::assertArrayNotHasKey('custom_text_1', WorkReportDisplayOptions::forPublic($report)['items'][0]);
    }

    public function testClientCanFillValuesButCannotChangeDefinitions(): void
    {
        $role = new EffectiveRole(91, 'Syntetický klient', 'client', true, ['invoices' => AccessLevel::WRITE->value, 'settings.branding' => AccessLevel::WRITE->value]);
        $id = $this->invoice();
        [$status, $body] = $this->save($id, ['title' => 'Výkaz', 'items' => [$this->row() + ['custom_text_1' => 'Klientská hodnota']]], role: $role);
        self::assertSame(200, $status);
        self::assertSame('Klientská hodnota', $body['items'][0]['custom_text_1']);
        $action = $this->container->get(ClientBrandingSettingsAction::class);
        $request = $this->request()->withAttribute('auth.effective_role', $role);
        $response = $action->update($request->withParsedBody(['work_report_custom_fields' => null]), new Response());
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('field_not_delegable', json_decode((string) $response->getBody(), true)['error']['code']);
        $response = $action->update($request->withParsedBody(['work_report_display_options' => ['custom_text_1' => true]]), new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testSettingsReachMeAndAreIsolated(): void
    {
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $stmt = $this->pdo->prepare('SELECT work_report_custom_fields FROM supplier WHERE id = ?');
        $stmt->execute([$source]); $before = $stmt->fetchColumn();
        $definitions = ['custom_text_1' => ['enabled' => true, 'label' => 'Číslo úkolu']];
        self::assertSame($definitions, $this->settings(['work_report_custom_fields' => $definitions])['work_report_custom_fields']);
        $response = $this->container->get(MeAction::class)($this->request('GET'), new Response());
        $suppliers = json_decode((string) $response->getBody(), true)['suppliers'];
        $found = array_values(array_filter($suppliers, fn (array $s): bool => (int) $s['id'] === $this->supplier));
        self::assertSame($definitions, $found[0]['work_report_custom_fields']);
        $stmt->execute([$source]); self::assertSame($before, $stmt->fetchColumn());
    }

    /** BEZ OPRAVY PADÁ: cache PDF konceptu po přejmenování stále obsahuje původní popisek. */
    public function testDefinitionChangeInvalidatesDraftPdfAndKeepsIssuedHtml(): void
    {
        $this->settings(['work_report_custom_fields' => ['custom_text_1' => ['enabled' => true, 'label' => 'Původní popisek']], 'work_report_display_options' => ['custom_text_1' => true]]);
        $draft = $this->invoice(); $issued = $this->invoice('issued');
        foreach ([$draft, $issued] as $id) $this->reports->save($id, $this->supplier, null, 'Výkaz', [$this->row() + ['custom_text_1' => 'Úkol 42']]);
        $pdf = $this->container->get(InvoicePdfRenderer::class);
        $invoices = $this->container->get(InvoiceRepository::class);
        $issuedHtml = $pdf->renderHtml($invoices->find($issued), includeCss: false);
        $path = $pdf->render($draft);
        self::assertFileExists($path);
        $this->settings(['work_report_custom_fields' => ['custom_text_1' => ['enabled' => true, 'label' => 'Nový popisek']]]);
        self::assertFileDoesNotExist($path);
        self::assertStringContainsString('Nový popisek', $pdf->renderHtml($invoices->find($draft), includeCss: false));
        self::assertSame($issuedHtml, $pdf->renderHtml($invoices->find($issued), includeCss: false));
    }

    public function testIssuedForceUpdateAndRequestedApprovalKeepOmittedFields(): void
    {
        $role = new EffectiveRole(92, 'Syntetická úprava vystavených', 'staff', true,
            ['invoices' => AccessLevel::WRITE->value, 'invoices.edit_issued' => AccessLevel::WRITE->value]);
        foreach (['issued', 'draft'] as $state) {
            $id = $this->invoice($state);
            $this->reports->save($id, $this->supplier, null, 'Výkaz', [$this->row() + ['custom_text_1' => 'Zachovat']]);
            if ($state === 'draft') $this->pdo->prepare("UPDATE invoices SET approval_status = 'requested' WHERE id = ?")->execute([$id]);
            [$status, $report] = $this->save($id, ['items' => [$this->row()]], $state === 'issued', $role);
            self::assertSame(200, $status);
            self::assertSame('Zachovat', $report['items'][0]['custom_text_1']);
            $stmt = $this->pdo->prepare('SELECT approval_status FROM invoices WHERE id = ?');
            $stmt->execute([$id]);
            if ($state === 'draft') self::assertSame('requested', $stmt->fetchColumn());
        }
    }

    public function testRemovingBillingAgreementWithoutItemsKeepsCustomValues(): void
    {
        $id = $this->invoice();
        $this->reports->save($id, $this->supplier, null, 'Výkaz', [$this->row() + ['custom_text_1' => 'Zachovat']]);
        $this->reports->saveBilling($id, $this->supplier, null,
            \MyInvoice\Service\WorkReport\WorkReportBilling::validate(['name' => 'Syntetický paušál', 'currency' => 'CZK', 'fixed_fee' => 1000, 'included_hours' => 2]), '2096-03');
        [$status, $report] = $this->save($id, ['billing_snapshot' => null]);
        self::assertSame(200, $status);
        self::assertNull($report['billing_snapshot']);
        self::assertSame('Zachovat', $report['items'][0]['custom_text_1']);
    }

    public function testApprovalEmailOmitsHiddenNewFieldsAndRawDefinitions(): void
    {
        $this->settings(['work_report_custom_fields' => ['custom_text_1' => ['enabled' => true, 'label' => 'HIDDEN-LABEL-SENTINEL']]]);
        $id = $this->invoice();
        $this->reports->save($id, $this->supplier, null, 'Výkaz', [$this->row() + ['custom_text_1' => 'HIDDEN-VALUE-SENTINEL']]);
        $invoice = $this->container->get(InvoiceRepository::class)->find($id);
        $vars = $this->container->get(ApprovalEmailVarsBuilder::class)->build($invoice, 'synthetic-token', true, 'cs');
        self::assertStringNotContainsString('HIDDEN-', json_encode($vars, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('custom_fields', $vars['work_report']);
        self::assertSame(1000.0, $vars['work_report']['items'][0]['rate']);
    }
}
