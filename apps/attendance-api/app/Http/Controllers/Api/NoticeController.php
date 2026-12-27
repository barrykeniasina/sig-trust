<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\Notifications\NoticeMail;
use App\Services\Organisation\OrgStructure;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Published notices follow the employee's placement. Editorial scope follows the account. */
final class NoticeController
{
    public function __construct(private OrgStructure $org, private NoticeMail $mail) {}

    private function today(): string
    {
        return now(config('attendance.timezone'))->toDateString();
    }

    private function published(User $user)
    {
        abort_unless($user->may('notice_board'), 403);
        $units = $this->mail->unitsFor($user);
        $today = $this->today();

        return DB::table('workforce_notices')->where('status', 'published')
            ->where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->where(fn ($q) => $q->whereNull('unit_id')->orWhereIn('unit_id', $units));
    }

    private function canManage(User $user, ?int $unit): bool
    {
        return $user->may('notices') && ($unit === null
            ? $user->role === Modules::LOCKED_ROLE
            : $user->coversUnit($unit));
    }

    private function audience(?int $unit): string
    {
        return $unit === null ? 'All SIG Workforce users' : ($this->org->path($unit) ?? 'Inactive unit');
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $manage = $request->boolean('manage');
        $today = $this->today();
        $units = [];
        if ($manage) {
            abort_unless($user->scope() !== 'own' && $user->may('notices'), 403);
            $scope = $user->unitIds();
            $query = DB::table('workforce_notices');
            if ($scope !== null) {
                $query->whereIn('unit_id', $scope);
            } elseif ($user->role !== Modules::LOCKED_ROLE) {
                $query->whereNotNull('unit_id');
            }
            foreach ($this->org->units() as $unit) {
                if ($unit->active && ($scope === null || in_array($unit->id, $scope, true))) {
                    $units[] = ['id' => $unit->id, 'label' => $this->audience($unit->id)];
                }
            }
            $query->orderByDesc('id');
        } else {
            $query = $this->published($user)->orderByDesc('pinned')->orderByDesc('starts_on')->orderByDesc('id');
        }
        $feed = ! $manage && $request->boolean('feed');
        $fields = ['id', 'title', 'kind', 'reference', 'unit_id', 'starts_on', 'ends_on', 'pinned'];
        if (! $feed) {
            $fields[] = 'body';
        }
        if ($manage) {
            $fields = array_merge($fields, ['revision', 'status']);
        }
        $rows = $feed ? $query->limit(3)->get($fields) : $query->get($fields);
        $history = $manage ? DB::table('notice_deliveries')->whereIntegerInRaw('notice_id', $rows->pluck('id')->all())
            ->selectRaw('notice_id, mode, attach_pdf, status, count(*) as total, sum(attempts) as attempts, max(updated_at) as last_at')
            ->groupBy('notice_id', 'mode', 'attach_pdf', 'status')->get()->groupBy('notice_id') : collect();
        foreach ($rows as $row) {
            if ($manage) {
                $row->delivery = $history->get($row->id, []);
            }
            $row->id = (int) $row->id;
            $row->unit_id = $row->unit_id === null ? null : (int) $row->unit_id;
            $row->pinned = (bool) $row->pinned;
            $row->audience = $this->audience($row->unit_id);
            if ($manage && $row->status === 'published') {
                if ($row->starts_on > $today) {
                    $row->status = 'scheduled';
                } elseif ($row->ends_on && $row->ends_on < $today) {
                    $row->status = 'expired';
                }
            }
        }

        return ['notices' => $rows, 'units' => $units];
    }

    private function fields(Request $request): array
    {
        $data = $request->validate([
            'kind' => 'required|in:announcement,circular',
            'unit_id' => 'present|nullable|integer|min:1',
            'title' => 'required|string|max:160',
            'body' => 'required|string|max:10000',
            'reference' => 'nullable|required_if:kind,circular|string|max:80',
            'pinned' => 'required|boolean',
            'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
        ]);
        $unit = $data['unit_id'] === null ? null : (int) $data['unit_id'];
        abort_unless($this->canManage($request->user(), $unit), 403);
        abort_if($unit && ! $this->org->units()->get($unit)?->active, 422);
        return $data + ['ends_on' => null, 'reference' => null];
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($user->may('notices', 'create'), 403);
        $data = $this->fields($request);
        return DB::transaction(function () use ($data, $user) {
            $id = DB::table('workforce_notices')->insertGetId($data + ['created_by' => $user->id, 'status' => 'draft']);
            Audit::record(Audit::actorFor($user), 'notice.created', 'notice:'.$id, ['unit' => $data['unit_id']]);
            return response()->json(['id' => $id], 201);
        });
    }

    public function edit(Request $request, int $id)
    {
        return $this->change($request, $id, 'edit');
    }

    public function distribution(Request $request, int $id)
    {
        $notice = DB::table('workforce_notices')->find($id);
        abort_unless($notice && $request->user()->may('notice_email', 'update') && $request->user()->may('notices', 'update')
            && $this->canManage($request->user(), $notice->unit_id), 403);
        abort_unless($notice->status === 'draft', 409);
        $plan = $this->mail->plan($notice);
        unset($plan['addresses']);
        return $plan + ['html' => $this->mail->html($notice, true)];
    }

    public function transition(Request $request, int $id, string $action)
    {
        return $this->change($request, $id, $action);
    }

    private function change(Request $request, int $id, string $action)
    {
        $user = $request->user();
        abort_unless($user->may('notices', $action === 'edit' ? 'create' : 'update'), 403);
        if ($action === 'retry' || ($action === 'publish' && ($request->boolean('email') || $request->boolean('attach_pdf')))) {
            abort_unless($user->may('notice_email', 'update'), 403);
        }
        $revision = $request->validate(['revision' => 'required|integer|min:1'])['revision'];
        return DB::transaction(function () use ($user, $request, $id, $revision, $action) {
            $notice = DB::table('workforce_notices')->lockForUpdate()->find($id);
            abort_unless($notice && $this->canManage($user, $notice->unit_id), 403);
            abort_if($notice->revision != $revision || $notice->status === 'archived'
                || (! in_array($action, ['archive', 'retry'], true) && $notice->status !== 'draft'), 409);
            $deliveries = DB::table('notice_deliveries')->where('notice_id', $id);
            if ($action === 'retry') {
                abort_unless($notice->status === 'published' && (! $notice->ends_on || $notice->ends_on >= $this->today()), 409);
                $count = $deliveries->where('status', 'failed')->update(['status' => 'pending', 'updated_at' => now('UTC')]);
                Audit::record(Audit::actorFor($user), 'notice.retry', 'notice:'.$id, ['count' => $count]);
                return response()->noContent();
            }
            if ($action === 'archive') {
                $deliveries->whereIn('status', ['pending', 'failed'])->update(['status' => 'cancelled', 'updated_at' => now('UTC')]);
            }
            if ($action === 'publish') {
                abort_if($notice->ends_on && $notice->ends_on < $this->today(), 422);
                abort_if($notice->unit_id && ! $this->org->units()->get($notice->unit_id)?->active, 422);
                $request->validate(['email' => 'boolean', 'attach_pdf' => 'boolean', 'token' => 'required_if:email,true|string']);
                if ($request->boolean('email')) {
                    $this->mail->queue($notice, (string) $request->input('token'), $request->boolean('attach_pdf'));
                }
            }
            $set = match ($action) {
                'publish' => ['status' => 'published', 'published_at' => now('UTC'), 'published_by' => $user->id],
                'archive' => ['status' => 'archived'],
                'edit' => $this->fields($request),
            };
            DB::table('workforce_notices')->where('id', $id)->update($set + ['revision' => $revision + 1]);
            Audit::record(Audit::actorFor($user), 'notice.'.$action, 'notice:'.$id,
                ['revision' => $revision + 1, 'unit' => array_key_exists('unit_id', $set) ? $set['unit_id'] : $notice->unit_id]);
            return response()->noContent();
        });
    }

    public function document(Request $request, int $id)
    {
        $notice = $this->published($request->user())->where('kind', 'circular')->find($id);
        abort_unless($notice, 404);
        return response($this->mail->pdf($notice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="workforce-circular-'.$id.'.pdf"',
        ]);
    }
}
