<?php

declare(strict_types=1);

/**
 * Schreibt den gesamten Bestand als Ordner, den Lodgedock einlesen kann
 * ("import-pmz"): export.json plus je Rechnung das ZUGFeRD-PDF unter pdf/<id>.pdf.
 *
 *   php bin/export-lodgedock.php                 # nach storage/lodgedock-export
 *   php bin/export-lodgedock.php /pfad/zum/ziel
 *
 * Liest nur. Benutzer und Passwoerter werden bewusst nicht exportiert.
 *
 * Der Ordner enthaelt Kundendaten und Rechnungen: nicht ins Repo, nicht in
 * den Docroot, nach dem Umzug loeschen.
 */

require __DIR__ . '/../vendor/autoload.php';

use Pmz\Domain\RecipientBlock;
use Pmz\Pdf\InvoiceDocument;
use Pmz\Repo\CustomerRepo;
use Pmz\Repo\InvoiceRepo;
use Pmz\Repo\SettingsRepo;
use Pmz\Support\Db;
use Pmz\Support\Env;

Env::load(__DIR__ . '/../.env');

$target = rtrim($argv[1] ?? dirname(__DIR__) . '/storage/lodgedock-export', '/');

if (file_exists($target . '/export.json')) {
    fwrite(STDERR, "In {$target} liegt schon ein Export. Ordner erst leeren oder anderen angeben.\n");
    exit(1);
}
if (!is_dir($target . '/pdf') && !mkdir($target . '/pdf', 0o700, true)) {
    fwrite(STDERR, "Ordner liess sich nicht anlegen: {$target}/pdf\n");
    exit(1);
}

$pdo       = Db::pdo();
$settings  = new SettingsRepo();
$customers = new CustomerRepo();
$repo      = new InvoiceRepo();
$document  = new InvoiceDocument();

// finalized_at schreibt PHP per date() in seiner Zeitzone, hier dieselbe.
// shortcut: created_at kommt von MySQL und wird gleich behandelt; stimmt nur,
// wenn PHP und MySQL dieselbe Zone haben - sonst liegt es um die Differenz daneben.
$stamp = static fn (string $local): string => (new DateTimeImmutable($local))->format(DATE_ATOM);

$all = static fn (string $table, string $order): array
    => $pdo->query('SELECT * FROM ' . Db::table($table) . ' ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC);

$json = static fn (?string $text): array
    => $text === null || $text === '' ? [] : json_decode($text, true, 32, JSON_THROW_ON_ERROR);

$items = [];
foreach ($all('invoice_items', '`invoice_id`, `sort_order`, `id`') as $item) {
    $items[(int) $item['invoice_id']][] = [
        'kind'             => (string) $item['kind'],
        'description'      => (string) $item['description'],
        'apartment_name'   => (string) ($item['apartment_name'] ?? ''),
        'date_from'        => $item['date_from'],
        'date_to'          => $item['date_to'],
        'beds'             => $item['beds'] !== null ? (int) $item['beds'] : null,
        'nights'           => $item['nights'] !== null ? (int) $item['nights'] : null,
        // DECIMAL(10,2) als Text: ein float wuerde 0.07 nicht exakt tragen.
        'quantity'         => (string) $item['quantity'],
        'price_mode'       => (string) ($item['price_mode'] ?? 'unit'),
        // Die Eingabe: brutto oder netto je nach prices_include_tax der Rechnung.
        'unit_price_cents' => (int) ($item['input_unit_price_cents'] ?? $item['unit_price_gross_cents']),
        'line_total_cents' => (int) ($item['input_line_cents'] ?? $item['line_gross_cents']),
        'tax_rate_bp'      => (int) $item['tax_rate_bp'],
        'tax_category'     => (string) $item['tax_category'],
        'exemption_reason' => (string) ($item['tax_exemption_reason'] ?? ''),
        'line_gross_cents' => (int) $item['line_gross_cents'],
        'line_net_cents'   => (int) $item['line_net_cents'],
    ];
}

$invoices = [];
$problems = [];
foreach ($all('invoices', '`id`') as $row) {
    $id    = (int) $row['id'];
    $draft = $row['status'] === 'draft';

    if ($draft) {
        // Wie InvoiceRepo::load(): Entwuerfe ziehen den Empfaenger live.
        $freeform = (string) ($row['customer_freeform'] ?? '');
        $customer = $freeform !== ''
            ? RecipientBlock::parse($freeform)->snapshot
            : $customers->snapshot($row['customer_id'] !== null ? $customers->find((int) $row['customer_id']) : null);
        $seller = null;
    } else {
        $customer = $json($row['customer_snapshot']);
        $seller   = $json($row['seller_snapshot']);
    }

    // Dieses System legt kein PDF ab, es rendert bei jedem Download aus den
    // eingefrorenen Daten. Der Export erzeugt deshalb genau das PDF, das der
    // Download heute liefern wuerde - Lodgedock bewahrt es danach unveraendert auf.
    $pdf = null;
    if (!$draft) {
        try {
            $bytes = $document->createHybrid($repo->load($id) ?? throw new RuntimeException('nicht lesbar'));
            file_put_contents("{$target}/pdf/{$id}.pdf", $bytes) !== false || throw new RuntimeException('nicht schreibbar');
            $pdf = ['file' => "pdf/{$id}.pdf", 'sha256' => hash('sha256', $bytes)];
        } catch (Throwable $e) {
            $problems[] = "Rechnung {$row['number']} (Id {$id}): PDF nicht erzeugbar - {$e->getMessage()}";
        }
    }

    $invoices[] = [
        'id'                 => $id,
        'status'             => (string) $row['status'],
        'doc_type'           => (string) $row['doc_type'],
        'number'             => $row['number'],
        'number_seq'         => $row['number_seq'] !== null ? (int) $row['number_seq'] : null,
        'number_year'        => $row['number_year'] !== null ? (int) $row['number_year'] : null,
        'invoice_date'       => (string) $row['invoice_date'],
        'service_from'       => $row['service_from'],
        'service_to'         => $row['service_to'],
        'subject'            => (string) $row['subject'],
        'customer'           => $customer,
        'seller'             => $seller,
        'payment_terms'      => (string) $row['payment_terms_text'],
        'closing_text'       => (string) ($row['closing_text'] ?? ''),
        'prices_include_tax' => (int) ($row['prices_include_tax'] ?? 1) === 1,
        'net_total_cents'    => (int) $row['net_total_cents'],
        'tax_total_cents'    => (int) $row['tax_total_cents'],
        'gross_total_cents'  => (int) $row['gross_total_cents'],
        'tax_breakdown'      => $json($row['tax_breakdown']),
        'cancels_invoice_id' => $row['cancels_invoice_id'] !== null ? (int) $row['cancels_invoice_id'] : null,
        'cancel_reason'      => (string) ($row['cancel_reason'] ?? ''),
        'finalized_at'       => $row['finalized_at'] !== null ? $stamp((string) $row['finalized_at']) : null,
        'created_at'         => $stamp((string) $row['created_at']),
        'pdf'                => $pdf,
        'items'              => $items[$id] ?? [],
    ];
}

$export = [
    'format'      => 'pmz-lodgedock-export',
    'version'     => 1,
    'exported_at' => date(DATE_ATOM),
    'seller'      => $settings->seller(),
    'defaults'    => [
        'subject'       => $settings->get('invoice_subject'),
        'payment_terms' => $settings->get('payment_terms_text'),
        'closing_text'  => $settings->get('closing_text'),
    ],
    'number_format' => $settings->get('number_format', '{seq}/{year}'),
    'counters'      => array_map(
        static fn (array $c): array => ['year' => (int) $c['number_year'], 'last_seq' => (int) $c['last_seq']],
        $all('number_counters', '`number_year`'),
    ),
    'apartments' => array_map(static fn (array $a): array => [
        'name'         => (string) $a['name'],
        'beds_default' => (int) $a['beds_default'],
        'sort_order'   => (int) $a['sort_order'],
        'is_active'    => (int) $a['is_active'] === 1,
    ], $all('apartments', '`sort_order`, `id`')),
    'customers' => array_map(static fn (array $c): array => [
        'company'      => (string) $c['company'],
        'contact_name' => (string) $c['contact_name'],
        'street'       => (string) $c['street'],
        'postcode'     => (string) $c['postcode'],
        'city'         => (string) $c['city'],
        'country_code' => (string) $c['country_code'],
        'email'        => (string) $c['email'],
        'phone'        => (string) $c['phone'],
        'vat_id'       => (string) $c['vat_id'],
        'notes'        => (string) ($c['notes'] ?? ''),
        'is_active'    => (int) $c['is_active'] === 1,
    ], $all('customers', '`id`')),
    'presets' => array_map(static fn (array $p): array => [
        'label'            => (string) $p['label'],
        'kind'             => (string) $p['kind'],
        'description'      => (string) $p['description_template'],
        'unit_price_cents' => $p['default_unit_price_gross_cents'] !== null ? (int) $p['default_unit_price_gross_cents'] : null,
        'tax_rate_bp'      => (int) $p['tax_rate_bp'],
        'tax_category'     => (string) $p['tax_category'],
        'exemption_reason' => (string) ($p['tax_exemption_reason'] ?? ''),
        'sort_order'       => (int) $p['sort_order'],
        'is_active'        => (int) $p['is_active'] === 1,
    ], $all('item_presets', '`sort_order`, `id`')),
    'invoices' => $invoices,
];

file_put_contents(
    $target . '/export.json',
    json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
) !== false || throw new RuntimeException('export.json liess sich nicht schreiben');
chmod($target . '/export.json', 0o600);

$count = static fn (string $status): int
    => count(array_filter($invoices, static fn (array $i): bool => $i['status'] === $status));

printf(
    "Export nach %s\n  %d Rechnung(en): %d Entwurf, %d final, %d storniert\n  %d Kunde(n), %d Wohnung(en), %d Vorlage(n)\n  Brutto gesamt (ohne Entwuerfe): %d Cent\n",
    $target,
    count($invoices),
    $count('draft'),
    $count('final'),
    $count('cancelled'),
    count($export['customers']),
    count($export['apartments']),
    count($export['presets']),
    array_sum(array_map(static fn (array $i): int => $i['status'] === 'draft' ? 0 : $i['gross_total_cents'], $invoices)),
);

if ($problems !== []) {
    fwrite(STDERR, "\nACHTUNG - Lodgedock wird diesen Export ablehnen:\n  " . implode("\n  ", $problems) . "\n");
    exit(2);
}
