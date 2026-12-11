<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CompanyProfile extends Model
{
    protected $fillable = [
        'company_name',
        'company_type',
        'bank_type',
        'tax_percentage',
        'account_number',
        'account_name',
        'address',
        'swift_code',
    ];

    public function jobTickets()
    {
        return $this->hasMany(JobTicket::class);
    }

    public function documentSetting(): HasOne
    {
        return $this->hasOne(CompanyDocumentSetting::class);
    }
}
