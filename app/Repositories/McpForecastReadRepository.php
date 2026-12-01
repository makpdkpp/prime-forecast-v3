<?php

namespace App\Repositories;

use App\Services\ProjectStatusService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class McpForecastReadRepository
{
    public function paginate(array $scope, ?int $year, ?int $quarter, ?string $dateFrom, ?string $dateTo, int $perPage): LengthAwarePaginator
    {
        $query = $this->baseQuery($scope, $year, $quarter, $dateFrom, $dateTo)
            ->select([
                't.transac_id',
                't.Product_detail',
                't.product_value',
                't.fiscalyear',
                't.user_id',
                't.team_id',
                't.contact_start_date',
                'company.company as company_name',
                'sales.nname as sales_first_name',
                'sales.surename as sales_last_name',
                'current_step.orderlv as step_order',
                'current_step.level as step_name',
                'latest_step.date as step_date',
            ])
            ->orderByDesc('t.product_value')
            ->orderBy('t.transac_id');

        return $query->paginate($perPage);
    }

    public function summary(array $scope, ?int $year, ?int $quarter, ?string $dateFrom, ?string $dateTo): array
    {
        $query = $this->baseQuery($scope, $year, $quarter, $dateFrom, $dateTo);

        return [
            'project_count' => (clone $query)->count('t.transac_id'),
            'forecast_value' => (float) ((clone $query)->sum('t.product_value') ?: 0),
            'win_value' => (float) ((clone $query)->where('current_step.orderlv', 5)->sum('t.product_value') ?: 0),
        ];
    }

    private function baseQuery(array $scope, ?int $year, ?int $quarter, ?string $dateFrom, ?string $dateTo)
    {
        $query = ProjectStatusService::base()
            ->leftJoin('company_catalog as company', 'company.company_id', '=', 't.company_id')
            ->leftJoin('user as sales', 'sales.user_id', '=', 't.user_id');

        if (($scope['type'] ?? null) === 'user') {
            $query->where('t.user_id', (int) $scope['id']);
        } elseif (($scope['type'] ?? null) === 'team') {
            $query->whereIn('t.team_id', array_map('intval', $scope['ids'] ?? []));
        }

        $date = ProjectStatusService::dateSql();
        ProjectStatusService::filterPeriod($query, $year, $quarter);
        if ($year === null && $quarter !== null) {
            $query->whereRaw("QUARTER($date) = ?", [$quarter]);
        }

        if ($dateFrom !== null) {
            $query->whereDate(DB::raw($date), '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate(DB::raw($date), '<=', $dateTo);
        }

        return $query;
    }
}
