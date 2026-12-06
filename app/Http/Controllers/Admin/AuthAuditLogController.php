<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuthAuditLog;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Yajra\DataTables\Facades\DataTables;

class AuthAuditLogController extends Controller
{
    public function index(): View
    {
        return view('admin.auth-audit-logs.index', [
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'email']),
            'events' => AuthAuditLog::EVENTS,
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $userFilter = $this->resolveUserFilter($request->query('user_id'));

        $validated = $request->validate([
            'user_id' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', 'string', 'in:'.implode(',', AuthAuditLog::EVENTS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $query = AuthAuditLog::query()
            ->with('user:id,name,email')
            ->when($userFilter, fn ($query, User $user) => $query->where('auth_audit_logs.user_id', $user->getKey()))
            ->when($validated['email'] ?? null, fn ($query, $email) => $query->where('auth_audit_logs.email_attempted', 'like', '%'.trim($email).'%'))
            ->when($validated['event'] ?? null, fn ($query, $event) => $query->where('auth_audit_logs.event', $event))
            ->when($validated['date_from'] ?? null, fn ($query, $date) => $query->where('auth_audit_logs.created_at', '>=', Carbon::parse($date)->startOfDay()))
            ->when($validated['date_to'] ?? null, fn ($query, $date) => $query->where('auth_audit_logs.created_at', '<=', Carbon::parse($date)->endOfDay()));

        return DataTables::eloquent($query)
            ->defaultOrder(fn ($query) => $query->orderByDesc('auth_audit_logs.created_at'))
            ->whitelist(['created_at', 'event', 'user.name', 'email_attempted', 'ip_address', 'user_agent'])
            ->addColumn('user_display', fn (AuthAuditLog $log): string => $log->user?->name ?? __('admin.copy.unknown_deleted_user'))
            ->addColumn('event_display', fn (AuthAuditLog $log): string => __(in_array($log->event, AuthAuditLog::EVENTS, true)
                ? 'security.audit_events.'.$log->event
                : 'security.audit_events.unknown'))
            ->editColumn('email_attempted', fn (AuthAuditLog $log): string => $log->email_attempted ?? '—')
            ->editColumn('ip_address', fn (AuthAuditLog $log): string => $log->ip_address ?? '—')
            ->editColumn('metadata', fn (AuthAuditLog $log): string => $log->metadata ? json_encode($log->metadata, JSON_UNESCAPED_SLASHES) : '—')
            ->editColumn('created_at', fn (AuthAuditLog $log): string => $log->created_at ? BusinessTime::format($log->created_at, 'd M Y H:i:s') : '—')
            ->only(['created_at', 'event', 'event_display', 'user_display', 'email_attempted', 'ip_address', 'user_agent', 'metadata'])
            ->toJson();
    }

    private function resolveUserFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }

        abort_unless(is_string($value) && ! ctype_digit($value), 404);

        $user = (new User)->resolveRouteBinding($value);
        abort_unless($user instanceof User, 404);

        return $user;
    }
}
