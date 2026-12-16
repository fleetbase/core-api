<?php

namespace Fleetbase\Http\Filter;

/**
 * Scopes the template list to what the caller's company may use: its own
 * templates, system templates and public templates (see Template::scopeAvailableFor()).
 *
 * Without a filter the list would get only the default company clause and hide
 * system and public templates.
 */
class TemplateFilter extends Filter
{
    public function queryForInternal(): void
    {
        $companyUuid = $this->session->get('company');

        $this->builder->where(function ($query) use ($companyUuid) {
            $query->where('company_uuid', $companyUuid)
                ->orWhere('is_system', true)
                ->orWhere('is_public', true);
        });
    }

    public function queryForPublic(): void
    {
        $this->queryForInternal();
    }
}
