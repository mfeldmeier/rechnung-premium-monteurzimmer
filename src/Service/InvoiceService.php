<?php

declare(strict_types=1);

namespace Pmz\Service;

use DomainException;
use PDO;
use Pmz\Domain\Calculator;
use Pmz\Domain\LineItem;
use Pmz\Domain\NumberGenerator;
use Pmz\Domain\RecipientBlock;
use Pmz\Domain\TaxCategory;
use Pmz\Domain\Totals;
use Pmz\Repo\CustomerRepo;
use Pmz\Repo\InvoiceRepo;
use Pmz\Repo\SettingsRepo;
use Pmz\Support\Db;

final class InvoiceService
{
    /**
     * Ersetzt beim Storno den Zahlungstext des Originals - "zahlbar innerhalb
     * von 14 Tagen" waere auf einer Gutschrift falsch.
     */
    public const CREDIT_NOTE_TERMS = 'Der Betrag wird erstattet bzw. mit offenen Forderungen verrechnet.';

    public function __construct(
        private readonly InvoiceRepo $invoices = new InvoiceRepo(),
        private readonly SettingsRepo $settings = new SettingsRepo(),
        private readonly CustomerRepo $customers = new CustomerRepo(),
    ) {
    }

    /**
     * Legt einen Entwurf an oder aktualisiert ihn. Entwuerfe tragen bewusst
     * keine Nummer - die kommt erst beim Finalisieren.
     */
    public function saveDraft(?int $id, array $input, ?int $userId = null): int
    {
        if ($id !== null) {
            $existing = $this->invoices->findRaw($id);
            if ($existing === null) {
                throw new DomainException("Rechnung {$id} existiert nicht.");
            }
            if ($existing['status'] !== 'draft') {
                throw new DomainException(
                    'Finalisierte Rechnungen sind unveraenderlich. Fuer eine Korrektur ein Storno erzeugen.'
                );
            }
        }

        $pricesIncludeTax = (bool) ($input['prices_include_tax'] ?? true);
        $computed         = $this->computeFromInput($input);

        $row = [
            'invoice_date'       => $input['invoice_date'] ?? date('Y-m-d'),
            'service_from'       => $this->nullIfBlank($input['service_from'] ?? null),
            'service_to'         => $this->nullIfBlank($input['service_to'] ?? null),
            'subject'            => (string) ($input['subject'] ?? $this->settings->get('invoice_subject')),
            'customer_id'        => isset($input['customer_id']) && $input['customer_id'] !== ''
                ? (int) $input['customer_id']
                : null,
            // Gefuellt heisst Freitextmodus. Der Block gehoert an die Rechnung,
            // nicht an den Kunden - nur er kennt die Zeilenaufteilung des PDFs.
            'customer_freeform'  => $this->nullIfBlank($input['customer_freeform'] ?? null),
            // Nur beim Import aus einer Buchungsbestaetigung gesetzt, und dort
            // eindeutig - sonst erzeugt dieselbe Mail zwei Entwuerfe. Ein
            // Storno erbt sie bewusst nicht, das braeche den Index.
            'booking_ref'        => $this->nullIfBlank($input['booking_ref'] ?? null),
            'payment_terms_text' => (string) ($input['payment_terms_text'] ?? $this->settings->get('payment_terms_text')),
            'closing_text'       => (string) ($input['closing_text'] ?? $this->settings->get('closing_text')),
            'prices_include_tax' => $pricesIncludeTax ? 1 : 0,
            'net_total_cents'    => $computed['net_total_cents'],
            'tax_total_cents'    => $computed['tax_total_cents'],
            'gross_total_cents'  => $computed['gross_total_cents'],
            'tax_breakdown'      => $this->encode($computed['tax_breakdown']),
        ];

        return Db::transaction(function () use ($id, $row, $computed, $userId): int {
            if ($id === null) {
                $row['status']            = 'draft';
                $row['doc_type']          = 'invoice';
                $row['customer_snapshot'] = $this->encode([]);
                $row['seller_snapshot']   = $this->encode([]);
                $row['created_by']        = $userId;
                $id = $this->invoices->insert($row);
            } else {
                $this->invoices->update($id, $row);
            }

            $this->invoices->replaceItems($id, $computed['items']);

            return $id;
        });
    }

    /**
     * Rechnet die Eingabe durch, ohne etwas zu speichern. Die PDF-Vorschau im
     * Editor laeuft darueber - sie soll denselben Weg nehmen wie das Speichern,
     * sonst zeigt sie am Ende etwas anderes, als hinterher auf der Rechnung steht.
     *
     * @param  array<string,mixed> $input
     * @return array{items:array<int,array<string,mixed>>,tax_breakdown:array,net_total_cents:int,tax_total_cents:int,gross_total_cents:int}
     */
    public function computeFromInput(array $input): array
    {
        $pricesIncludeTax = (bool) ($input['prices_include_tax'] ?? true);
        $itemsInput       = array_values($input['items'] ?? []);
        $lineItems        = array_map(
            fn (array $raw): LineItem => $this->toLineItem($raw, $pricesIncludeTax),
            $itemsInput,
        );

        $totals = Calculator::compute($lineItems);

        return [
            'items'             => $this->persistableItems($itemsInput, $lineItems, $totals),
            'tax_breakdown'     => $totals->breakdownToArray(),
            'net_total_cents'   => $totals->netTotalCents,
            'tax_total_cents'   => $totals->taxTotalCents,
            'gross_total_cents' => $totals->grossTotalCents,
        ];
    }

    /** @return array<string,mixed> das fertige Rechnungs-Array laut Datenvertrag */
    public function finalize(int $id): array
    {
        Db::transaction(function (PDO $pdo) use ($id): void {
            $row = $this->invoices->findRaw($id);

            if ($row === null) {
                throw new DomainException("Rechnung {$id} existiert nicht.");
            }
            if ($row['status'] !== 'draft') {
                throw new DomainException('Nur Entwuerfe koennen finalisiert werden.');
            }
            if ($this->invoices->itemsRaw($id) === []) {
                throw new DomainException('Eine Rechnung ohne Positionen kann nicht finalisiert werden.');
            }

            $customerSnapshot = $this->snapshotForFinalizing($row);

            $year   = (int) substr((string) $row['invoice_date'], 0, 4);
            $number = $this->numberGenerator()->allocate($pdo, $year);

            $this->invoices->update($id, [
                'status'            => 'final',
                'number'            => $number['number'],
                'number_seq'        => $number['seq'],
                'number_year'       => $number['year'],
                'customer_snapshot' => $this->encode($customerSnapshot),
                'seller_snapshot'   => $this->encode($this->settings->seller()),
                'finalized_at'      => date('Y-m-d H:i:s'),
            ]);
        });

        $invoice = $this->invoices->load($id);
        if ($invoice === null) {
            throw new DomainException("Rechnung {$id} ist nach dem Finalisieren nicht lesbar.");
        }

        return $invoice;
    }

    /**
     * Erzeugt eine Storno-Rechnung mit eigener Nummer und setzt das Original
     * auf "cancelled". Die Betraege bleiben positiv; dass es sich um eine
     * Gutschrift handelt, steckt im doc_type (ZUGFeRD-Typcode 381).
     */
    public function cancel(int $id, string $reason): int
    {
        return Db::transaction(function (PDO $pdo) use ($id, $reason): int {
            $original = $this->invoices->findRaw($id);

            if ($original === null) {
                throw new DomainException("Rechnung {$id} existiert nicht.");
            }
            if ($original['status'] !== 'final') {
                throw new DomainException('Nur finalisierte Rechnungen koennen storniert werden.');
            }

            $year   = (int) date('Y');
            $number = $this->numberGenerator()->allocate($pdo, $year);

            $stornoId = $this->invoices->insert([
                'status'             => 'final',
                'doc_type'           => 'credit_note',
                'number'             => $number['number'],
                'number_seq'         => $number['seq'],
                'number_year'        => $number['year'],
                'invoice_date'       => date('Y-m-d'),
                'service_from'       => $original['service_from'],
                'service_to'         => $original['service_to'],
                'subject'            => $original['subject'],
                'customer_id'        => $original['customer_id'],
                'customer_freeform'  => $original['customer_freeform'] ?? null,
                'customer_snapshot'  => $original['customer_snapshot'],
                'seller_snapshot'    => $original['seller_snapshot'],
                'payment_terms_text' => self::CREDIT_NOTE_TERMS,
                'closing_text'       => $original['closing_text'],
                'prices_include_tax' => $original['prices_include_tax'] ?? 1,
                'net_total_cents'    => $original['net_total_cents'],
                'tax_total_cents'    => $original['tax_total_cents'],
                'gross_total_cents'  => $original['gross_total_cents'],
                'tax_breakdown'      => $original['tax_breakdown'],
                'cancels_invoice_id' => $id,
                'cancel_reason'      => $reason,
                'created_by'         => $original['created_by'],
                'finalized_at'       => date('Y-m-d H:i:s'),
            ]);

            $items = array_map(static function (array $row): array {
                unset($row['id'], $row['invoice_id'], $row['sort_order']);

                return $row;
            }, $this->invoices->itemsRaw($id));

            $this->invoices->replaceItems($stornoId, $items);
            $this->invoices->update($id, ['status' => 'cancelled']);

            return $stornoId;
        });
    }

    /**
     * Welche Anschrift beim Finalisieren eingefroren wird.
     *
     * Im Freitextmodus wird sie aus dem Block gelesen. Erst hier wird das zur
     * Bedingung: ZUGFeRD verlangt Name, Ort und Land (BT-44, BT-50, BT-53),
     * und ab dem Finalisieren gibt es keine Gelegenheit mehr nachzubessern.
     *
     * @param  array<string,mixed> $row Rohzeile laut InvoiceRepo::findRaw()
     * @return array<string,string>
     */
    private function snapshotForFinalizing(array $row): array
    {
        $freeform = $this->nullIfBlank($row['customer_freeform'] ?? null);

        if ($freeform !== null) {
            $block = RecipientBlock::parse($freeform);

            if (!$block->isComplete()) {
                throw new DomainException('Rechnungsempfänger: ' . $block->problem);
            }

            return $block->snapshot;
        }

        $customerRow = $row['customer_id'] !== null ? $this->customers->find((int) $row['customer_id']) : null;

        if ($customerRow === null) {
            throw new DomainException('Ohne Kunde keine Rechnung.');
        }

        return $this->customers->snapshot($customerRow);
    }

    /**
     * Die Nummer, die beim naechsten Finalisieren vergeben wuerde. Unverbindlich:
     * wer zwischendurch eine andere Rechnung finalisiert, verschiebt sie.
     */
    public function nextNumber(?int $year = null): string
    {
        return $this->numberGenerator()->peek(Db::pdo(), $year ?? (int) date('Y'));
    }

    private function numberGenerator(): NumberGenerator
    {
        return new NumberGenerator(
            $this->settings->get('number_format', '{seq}/{year}'),
            $this->settings->get('number_reset_yearly', '1') === '1',
        );
    }

    private function toLineItem(array $raw, bool $pricesIncludeTax = true): LineItem
    {
        $kind     = (string) ($raw['kind'] ?? LineItem::KIND_CUSTOM);
        $category = (string) ($raw['tax_category'] ?? TaxCategory::STANDARD);
        $rateBp   = $category === TaxCategory::STANDARD ? (int) ($raw['tax_rate_bp'] ?? 1900) : 0;

        $beds     = $this->intOrNull($raw['beds'] ?? null);
        $dateFrom = $this->nullIfBlank($raw['date_from'] ?? null);
        $dateTo   = $this->nullIfBlank($raw['date_to'] ?? null);

        // Bei Uebernachtungen ergibt sich die Menge aus Betten mal Naechten,
        // damit Eingabe und Rechnung nicht auseinanderlaufen koennen.
        if ($kind === LineItem::KIND_ACCOMMODATION && $beds !== null && $dateFrom !== null && $dateTo !== null) {
            $nights   = LineItem::nightsBetween($dateFrom, $dateTo);
            $quantity = (float) ($beds * $nights);
        } else {
            $nights   = $this->intOrNull($raw['nights'] ?? null);
            $quantity = (float) ($raw['quantity'] ?? 1);
        }

        // Bei "total" gibt die Zeilensumme den Ton an; der Einzelpreis wird
        // daraus abgeleitet und nicht aus der Eingabe uebernommen.
        $priceMode = ($raw['price_mode'] ?? LineItem::MODE_UNIT) === LineItem::MODE_TOTAL
            ? LineItem::MODE_TOTAL
            : LineItem::MODE_UNIT;

        return new LineItem(
            kind: $kind,
            description: trim((string) ($raw['description'] ?? '')),
            quantity: $quantity,
            unitPriceGrossCents: (int) ($raw['unit_price_gross_cents'] ?? 0),
            taxRateBp: $rateBp,
            taxCategory: $category,
            taxExemptionReason: $this->nullIfBlank($raw['tax_exemption_reason'] ?? null),
            apartmentName: $this->nullIfBlank($raw['apartment_name'] ?? null),
            beds: $beds,
            nights: $nights,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            priceMode: $priceMode,
            lineTotalGrossCents: $priceMode === LineItem::MODE_TOTAL
                ? (int) ($raw['line_gross_cents'] ?? 0)
                : null,
            priceIncludesTax: $pricesIncludeTax,
        );
    }

    /**
     * @param  array<int,array<string,mixed>> $itemsInput
     * @param  LineItem[]                     $lineItems
     * @return array<int,array<string,mixed>>
     */
    private function persistableItems(array $itemsInput, array $lineItems, Totals $totals): array
    {
        $out = [];

        foreach ($lineItems as $i => $item) {
            $out[] = [
                'kind'                   => $item->kind,
                'description'            => $item->description,
                'apartment_id'           => $this->intOrNull($itemsInput[$i]['apartment_id'] ?? null),
                'apartment_name'         => $item->apartmentName,
                'date_from'              => $item->dateFrom,
                'date_to'                => $item->dateTo,
                'beds'                   => $item->beds,
                'nights'                 => $item->nights,
                'quantity'               => $item->quantity,
                // Bei Modus "total" wird der Einzelpreis gerundet abgelegt.
                // Massgeblich bleibt line_gross_cents - die Anzeige rechnet
                // den genauen Wert jederzeit daraus zurueck.
                'unit_price_gross_cents' => (int) round($item->unitPriceCents()),
                'price_mode'             => $item->priceMode,
                // Die Eingabe im Original: im Netto-Modus steht in den beiden
                // Spalten darueber der hochgerechnete Bruttowert, und daraus
                // zurueckgerechnet wandert der Nettopreis beim naechsten
                // Speichern um einen Cent.
                'input_unit_price_cents' => $item->unitPriceGrossCents,
                'input_line_cents'       => $item->priceMode === LineItem::MODE_TOTAL
                    ? (int) $item->lineTotalGrossCents
                    : (int) round($item->unitPriceGrossCents * $item->quantity),
                'tax_rate_bp'            => $item->taxRateBp,
                'tax_category'           => $item->taxCategory,
                'tax_exemption_reason'   => $item->taxExemptionReason,
                'line_gross_cents'       => $totals->lineGrossCents[$i],
                'line_net_cents'         => $totals->lineNetCents[$i],
            ];
        }

        return $out;
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function nullIfBlank(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        return ($value === null || $value === '') ? null : (string) $value;
    }

    private function intOrNull(mixed $value): ?int
    {
        return ($value === null || $value === '') ? null : (int) $value;
    }
}
