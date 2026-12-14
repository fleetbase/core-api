<?php

namespace Fleetbase\Http\Filter;

/**
 * Scopes the widget list to widgets on dashboards of the caller's company.
 *
 * Widgets have no `company_uuid` column, so the default list clause cannot
 * scope them; without this filter the list returned every company's widgets.
 */
class DashboardWidgetFilter extends Filter
{
    public function queryForInternal(): void
    {
        $companyUuid = $this->session->get('company');

        $this->builder->whereHas('dashboard', function ($query) use ($companyUuid) {
            $query->where('company_uuid', $companyUuid);
        });
    }

    public function queryForPublic(): void
    {
        $this->queryForInternal();
    }
}
