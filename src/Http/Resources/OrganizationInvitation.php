<?php

namespace Fleetbase\Http\Resources;

/**
 * An invitation to join an organization, as the person invited sees it.
 */
class OrganizationInvitation extends FleetbaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function toArray($request)
    {
        $company = $this->subject;

        return [
            'id'           => $this->public_id,
            'organization' => [
                'id'       => $company->public_id,
                'name'     => $company->name,
                'logo_url' => $company->logo_url,
            ],
            'role'         => $this->grantedRole($company)?->name,
            'invited_by'   => $this->createdBy?->name,
            'expires_at'   => $this->expires_at,
            'created_at'   => $this->created_at,
        ];
    }
}
