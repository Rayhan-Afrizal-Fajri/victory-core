<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PesananSizeBreakdown extends Model
{
    protected $fillable = [
        'pesanan_id',
        'color',
        'size_label',
        'fabric_spec',
        'qty',
        'sort_order',
        'harga_jual_per_pcs'
    ];

    public function pesanan()
    {
        return $this->belongsTo(Pesanan::class);
    }

    /**
     * Format Order Entry breakdown (warna, fabric, size, qty) for customer-facing documents.
     */
    public function toDocumentDescription(): string
    {
        $parts = array_values(array_filter([
            $this->color ? trim((string) $this->color) : null,
            $this->fabric_spec ? trim((string) $this->fabric_spec) : null,
            $this->size_label ? trim((string) $this->size_label) : null,
        ], fn (?string $value) => $value !== null && $value !== ''));

        $label = implode(' - ', $parts);
        $qty = (int) ($this->qty ?? 0);

        if ($label === '') {
            return $qty > 0 ? "{$qty}pcs" : '';
        }

        return $qty > 0 ? "{$label}: {$qty}pcs" : $label;
    }
}
