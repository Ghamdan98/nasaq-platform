<?php

namespace App\Support;

use App\Models\CompanyMembership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class CompanyScope
{
    public static function id(Request $request): string
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless($membership instanceof CompanyMembership, 403, 'يلزم سياق منشأة موثوق.');

        return (string) $membership->company_id;
    }

    public static function query(Builder $query, Request $request): Builder
    {
        return $query->where($query->getModel()->qualifyColumn('company_id'), self::id($request));
    }

    public static function assert(Model $model, Request $request): void
    {
        abort_unless((string) $model->getAttribute('company_id') === self::id($request), 404);
    }
}
