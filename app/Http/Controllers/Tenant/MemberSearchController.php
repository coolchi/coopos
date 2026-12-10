<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\MemberStatus;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $query = $request->query('q', '');
        $excludeUuid = $request->query('exclude');
        $status = $request->query('status');
        $limit = min((int) $request->query('limit', 20), 50);
        $withBankAccounts = $request->boolean('with_bank_accounts');

        $uuid = $request->query('uuid');

        $membersQuery = Member::query()
            ->select(['uuid', 'first_name', 'last_name', 'membership_number', 'status'])
            ->when($withBankAccounts, fn ($q) => $q->addSelect('id')->with('bankAccounts'))
            ->when($status === 'active', fn ($q) => $q->where('status', MemberStatus::Active))
            ->when($excludeUuid, fn ($q) => $q->where('uuid', '!=', $excludeUuid));

        if ($uuid) {
            $membersQuery->where('uuid', $uuid)->limit(1);
        } else {
            $membersQuery
                ->when($query !== '', function ($q) use ($query) {
                    $q->where(function ($inner) use ($query) {
                        $inner->where('first_name', 'like', "%{$query}%")
                            ->orWhere('last_name', 'like', "%{$query}%")
                            ->orWhere('membership_number', 'like', "%{$query}%");
                    });
                })
                ->orderBy('first_name')
                ->limit($limit);
        }

        $members = $membersQuery
            ->get()
            ->map(function (Member $m) use ($withBankAccounts) {
                $data = [
                    'uuid' => $m->uuid,
                    'name' => $m->fullName(),
                    'membership_number' => $m->membership_number,
                    'status' => $m->status->value,
                ];
                if ($withBankAccounts) {
                    $data['bank_accounts'] = $m->bankAccounts->map(fn ($a) => [
                        'uuid' => $a->uuid,
                        'label' => $a->bank_name.' · '.$a->account_number,
                        'bank_name' => $a->bank_name,
                        'account_number' => $a->account_number,
                        'account_name' => $a->account_name,
                        'is_primary' => (bool) $a->is_primary,
                    ])->values();
                }

                return $data;
            });

        return response()->json(['members' => $members]);
    }
}
