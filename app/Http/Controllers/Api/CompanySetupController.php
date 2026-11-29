<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanyProvisioningState;
use App\Models\User;
use App\Services\CompanyContextService;
use App\Support\CompanyPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class CompanySetupController extends Controller
{
    private const PROFILE_FIELDS = [
        'legal_name',
        'trade_name',
        'commercial_registration_number',
        'phone',
        'contact_email',
        'address',
    ];

    public function bootstrapStatus(Request $request)
    {
        $this->rejectClientCompanyId($request);
        $state = CompanyProvisioningState::query()->findOrFail(1);

        return response()->json([
            'company_exists' => $state->primary_company_id !== null,
            'can_bootstrap' => $state->primary_company_id === null && $request->user()->isAdmin(),
        ]);
    }

    public function bootstrap(Request $request, CompanyContextService $context)
    {
        $this->rejectClientCompanyId($request);
        abort_unless($request->user()->isAdmin(), 403, 'إنشاء المنشأة الأولى متاح لمسؤول النظام فقط.');
        abort_unless($request->user()->currentAccessToken() instanceof PersonalAccessToken, 403, 'يلزم تسجيل الدخول بجلسة API موثوقة.');

        $profile = $request->validate($this->profileRules());
        $company = DB::transaction(function () use ($request, $profile) {
            $state = CompanyProvisioningState::query()->lockForUpdate()->findOrFail(1);
            abort_if($state->primary_company_id !== null, 409, 'تم إنشاء المنشأة الأولى مسبقًا؛ إنشاء منشأة ثانية غير متاح.');

            $company = Company::create(array_merge($profile, [
                'setup_status' => 'draft',
                'setup_revision' => 0,
                'created_by' => $request->user()->getKey(),
            ]));

            CompanyMembership::create([
                'company_id' => $company->getKey(),
                'user_id' => $request->user()->getKey(),
                'role' => 'owner',
                'status' => 'active',
                'created_by' => $request->user()->getKey(),
            ]);

            $state->primary_company_id = $company->getKey();
            $state->save();

            $this->audit($request, $company, 'company_bootstrapped', null, $this->profileValues($company));

            return $company;
        });

        $membership = $context->activate($request, $company->getKey());

        return response()->json([
            'setup' => $this->setupPayload($company->fresh()),
            'context' => $this->contextPayload($membership),
        ], 201);
    }

    public function memberships(Request $request)
    {
        $this->rejectClientCompanyId($request);
        abort_if($request->user()->role === 'developer', 403, 'حساب المطور لا يملك عضويات أعمال.');
        $memberships = CompanyMembership::query()
            ->with('company:id,legal_name,setup_status')
            ->where('user_id', $request->user()->getKey())
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        return response()->json([
            'memberships' => $memberships->map(fn (CompanyMembership $membership) => [
                'company_id' => $membership->company_id,
                'company_name' => $membership->company->legal_name,
                'role' => $membership->role,
                'permissions' => $membership->effectivePermissions(),
                'setup_status' => $membership->company->setup_status,
            ]),
        ]);
    }

    public function selectContext(Request $request, CompanyContextService $context)
    {
        $data = $request->validate([
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
        ]);
        $membership = $context->activate($request, $data['company_id']);
        $this->audit($request, $membership->company, 'company_context_selected', null, [
            'membership_id' => $membership->getKey(),
        ]);

        return response()->json(['context' => $this->contextPayload($membership)]);
    }

    public function currentContext(Request $request)
    {
        $membership = $this->membership($request);

        return response()->json(['context' => $this->contextPayload($membership)]);
    }

    public function show(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('view_company_setup'), 403);

        return response()->json(['setup' => $this->setupPayload($membership->company)]);
    }

    public function updateDraft(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('manage_company_setup'), 403);
        $data = $request->validate(array_merge($this->profileRules(), [
            'revision' => ['required', 'integer', 'min:0'],
        ]));
        $changes = array_intersect_key($data, array_flip(self::PROFILE_FIELDS));
        if ($changes === []) {
            throw ValidationException::withMessages(['setup' => 'أدخل تعديلًا واحدًا على الأقل لحفظ المسودة.']);
        }

        $company = DB::transaction(function () use ($request, $membership, $data, $changes) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            abort_if($company->setup_status === 'completed', 409, 'ملف الإعداد الأولي مكتمل ولا يقبل تعديلًا عبر هذه الواجهة.');
            abort_if((int) $data['revision'] !== $company->setup_revision, 409, 'تغيرت المسودة؛ أعد تحميلها قبل الحفظ.');

            $oldValues = array_intersect_key($company->getAttributes(), $changes);
            $company->fill($changes);
            $company->setup_revision++;
            $company->setup_status = 'draft';
            $company->reviewed_revision = null;
            $company->reviewed_by = null;
            $company->reviewed_at = null;
            $company->save();

            $this->audit($request, $company, 'company_setup_draft_saved', $oldValues, $changes);

            return $company;
        });

        return response()->json(['setup' => $this->setupPayload($company)]);
    }

    public function review(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('review_company_setup'), 403);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0']]);

        $company = DB::transaction(function () use ($request, $membership, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            abort_if($company->setup_status === 'completed', 409, 'الإعداد مكتمل.');
            abort_if((int) $data['revision'] !== $company->setup_revision, 409, 'تغيرت المسودة؛ أعد تحميل الملخص قبل مراجعته.');
            if (blank($company->legal_name)) {
                throw ValidationException::withMessages(['legal_name' => 'أدخل الاسم القانوني قبل مراجعة الملخص.']);
            }

            $company->setup_status = 'reviewed';
            $company->reviewed_revision = $company->setup_revision;
            $company->reviewed_by = $request->user()->getKey();
            $company->reviewed_at = now();
            $company->save();

            $this->audit($request, $company, 'company_setup_reviewed', null, [
                'revision' => $company->setup_revision,
            ]);

            return $company;
        });

        return response()->json(['setup' => $this->setupPayload($company)]);
    }

    public function complete(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('complete_company_setup'), 403);
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'confirmation' => ['required', 'accepted'],
        ]);

        $company = DB::transaction(function () use ($request, $membership, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            abort_if($company->setup_status === 'completed', 409, 'الإعداد مكتمل مسبقًا.');
            abort_if(
                (int) $data['revision'] !== $company->setup_revision
                || $company->reviewed_revision !== $company->setup_revision
                || $company->setup_status !== 'reviewed',
                409,
                'راجع الملخص الحالي قبل اعتماد الإعداد.'
            );

            $company->setup_status = 'completed';
            $company->completed_by = $request->user()->getKey();
            $company->completed_at = now();
            $company->save();

            $this->audit($request, $company, 'company_setup_completed', null, [
                'revision' => $company->setup_revision,
            ]);

            return $company;
        });

        return response()->json(['setup' => $this->setupPayload($company)]);
    }

    public function eligibleUsers(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('manage_company_members'), 403);

        $users = User::query()
            ->where('status', 'active')
            ->where('role', '!=', 'developer')
            ->whereDoesntHave('companyMemberships', fn ($query) => $query->where('company_id', $membership->company_id))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return response()->json(['users' => $users]);
    }

    public function members(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('manage_company_members'), 403);

        $members = CompanyMembership::query()
            ->with('user:id,name,email')
            ->where('company_id', $membership->company_id)
            ->orderBy('id')
            ->get()
            ->map(fn (CompanyMembership $member) => $this->memberPayload($member));

        return response()->json(['members' => $members]);
    }

    public function addMember(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('manage_company_members'), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['required', Rule::in(CompanyPermissions::ROLES)],
            'additional_permissions' => ['sometimes', 'array'],
            'additional_permissions.*' => [Rule::in(CompanyPermissions::available())],
        ]);

        $member = DB::transaction(function () use ($request, $membership, $data) {
            $user = User::query()->lockForUpdate()->findOrFail($data['user_id']);
            abort_if($user->status !== 'active' || $user->role === 'developer', 422, 'لا يمكن إضافة هذا الحساب كعضو منشأة.');
            abort_if(
                CompanyMembership::query()->where('company_id', $membership->company_id)->where('user_id', $user->getKey())->exists(),
                409,
                'للمستخدم عضوية سابقة في هذه المنشأة.'
            );

            $member = CompanyMembership::create([
                'company_id' => $membership->company_id,
                'user_id' => $user->getKey(),
                'role' => $data['role'],
                'permissions_json' => $data['additional_permissions'] ?? [],
                'status' => 'active',
                'created_by' => $request->user()->getKey(),
            ]);

            $this->audit($request, $membership->company, 'company_membership_created', null, [
                'membership_id' => $member->getKey(),
                'user_id' => $user->getKey(),
                'role' => $member->role,
                'status' => $member->status,
                'additional_permissions' => $member->permissions_json ?? [],
            ], CompanyMembership::class, $member->getKey());

            return $member->load('user');
        });

        return response()->json(['member' => $this->memberPayload($member)], 201);
    }

    public function updateMember(Request $request, int $membershipId)
    {
        $companyMembership = $this->membership($request);
        abort_unless($companyMembership->hasPermission('manage_company_members'), 403);
        $data = $request->validate([
            'role' => ['sometimes', 'required', Rule::in(CompanyPermissions::ROLES)],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'additional_permissions' => ['sometimes', 'array'],
            'additional_permissions.*' => [Rule::in(CompanyPermissions::available())],
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['membership' => 'حدد دورًا أو حالة لتحديث العضوية.']);
        }

        $member = DB::transaction(function () use ($request, $companyMembership, $membershipId, $data) {
            Company::query()->lockForUpdate()->findOrFail($companyMembership->company_id);
            $member = CompanyMembership::query()
                ->where('company_id', $companyMembership->company_id)
                ->lockForUpdate()
                ->findOrFail($membershipId);
            $newRole = $data['role'] ?? $member->role;
            $newStatus = $data['status'] ?? $member->status;
            $additionalPermissions = $data['additional_permissions']
                ?? ($newRole !== $member->role ? [] : ($member->permissions_json ?? []));

            if ($member->role === 'owner' && $member->status === 'active' && ($newRole !== 'owner' || $newStatus !== 'active')) {
                $activeOwners = CompanyMembership::query()
                    ->where('company_id', $companyMembership->company_id)
                    ->where('role', 'owner')
                    ->where('status', 'active')
                    ->count();
                abort_if($activeOwners <= 1, 422, 'لا يمكن تعطيل أو خفض دور آخر مالك نشط.');
            }

            $oldValues = [
                'role' => $member->role,
                'status' => $member->status,
                'additional_permissions' => $member->permissions_json ?? [],
            ];
            $member->fill([
                'role' => $newRole,
                'status' => $newStatus,
                'permissions_json' => $additionalPermissions,
            ])->save();
            if ($member->status !== 'active') {
                app(CompanyContextService::class)->clearCompanyFromUserTokens($member->user_id, $member->company_id);
            }

            $this->audit($request, $companyMembership->company, 'company_membership_updated', $oldValues, [
                'membership_id' => $member->getKey(),
                'user_id' => $member->user_id,
                'role' => $member->role,
                'status' => $member->status,
                'additional_permissions' => $member->permissions_json ?? [],
            ], CompanyMembership::class, $member->getKey());

            return $member->load('user');
        });

        return response()->json(['member' => $this->memberPayload($member)]);
    }

    public function removeMember(Request $request, int $membershipId)
    {
        $companyMembership = $this->membership($request);
        abort_unless($companyMembership->hasPermission('manage_company_members'), 403);

        DB::transaction(function () use ($request, $companyMembership, $membershipId) {
            Company::query()->lockForUpdate()->findOrFail($companyMembership->company_id);
            $member = CompanyMembership::query()
                ->where('company_id', $companyMembership->company_id)
                ->lockForUpdate()
                ->findOrFail($membershipId);

            if ($member->role === 'owner' && $member->status === 'active') {
                $activeOwners = CompanyMembership::query()
                    ->where('company_id', $companyMembership->company_id)
                    ->where('role', 'owner')
                    ->where('status', 'active')
                    ->count();
                abort_if($activeOwners <= 1, 422, 'لا يمكن إزالة آخر مالك نشط للمنشأة.');
            }

            $this->audit($request, $companyMembership->company, 'company_membership_removed', [
                'membership_id' => $member->getKey(),
                'user_id' => $member->user_id,
                'role' => $member->role,
                'status' => $member->status,
            ], null, CompanyMembership::class, $member->getKey());
            app(CompanyContextService::class)->clearCompanyFromUserTokens($member->user_id, $member->company_id);
            $member->delete();
        });

        return response()->json(['message' => 'تم إلغاء العضوية.']);
    }

    private function membership(Request $request): CompanyMembership
    {
        return $request->attributes->get('company_membership');
    }

    private function setupPayload(Company $company): array
    {
        return [
            'profile' => $this->profileValues($company),
            'status' => $company->setup_status,
            'revision' => $company->setup_revision,
            'reviewed_revision' => $company->reviewed_revision,
            'reviewed_at' => $company->reviewed_at,
            'completed_at' => $company->completed_at,
        ];
    }

    private function profileValues(Company $company): array
    {
        return $company->only(self::PROFILE_FIELDS);
    }

    private function contextPayload(CompanyMembership $membership): array
    {
        return [
            'company_name' => $membership->company->legal_name,
            'setup_status' => $membership->company->setup_status,
            'role' => $membership->role,
            'permissions' => $membership->effectivePermissions(),
        ];
    }

    private function memberPayload(CompanyMembership $membership): array
    {
        return [
            'id' => $membership->getKey(),
            'user' => $membership->user->only(['id', 'name', 'email']),
            'role' => $membership->role,
            'status' => $membership->status,
            'permissions' => $membership->effectivePermissions(),
            'additional_permissions' => $membership->permissions_json ?? [],
        ];
    }

    private function profileRules(): array
    {
        return [
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'trade_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'commercial_registration_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    private function rejectClientCompanyId(Request $request): void
    {
        $body = $request->json()->all() + $request->request->all();
        if (
            array_key_exists('company_id', $body)
            || $request->query->has('company_id')
            || $request->headers->has('X-Company-ID')
        ) {
            throw ValidationException::withMessages([
                'company_id' => 'لا يقبل هذا المسار معرف منشأة من العميل.',
            ]);
        }
    }

    private function audit(
        Request $request,
        Company $company,
        string $action,
        ?array $oldValues,
        ?array $newValues,
        string $entityType = Company::class,
        int|string|null $entityId = null
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->getKey(),
            'company_id' => $company->getKey(),
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => is_int($entityId) ? $entityId : null,
            'entity_uuid' => $entityType === Company::class ? $company->getKey() : null,
            'old_values_json' => $oldValues,
            'new_values_json' => $newValues,
            'ip_address' => $request->ip(),
        ]);
    }
}
