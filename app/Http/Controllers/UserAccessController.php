<?php

namespace App\Http\Controllers;

use App\Http\Requests\AccessRequest;
use App\Http\Resources\AccessUserResource;
use App\Models\User;
use App\Services\UserAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class UserAccessController extends Controller
{
    public function __construct(private UserAccessService $access) {}

    public function index(): AnonymousResourceCollection
    {
        return AccessUserResource::collection(User::with('role')->orderBy('id')->paginate(25));
    }

    public function show(User $user): AccessUserResource
    {
        return new AccessUserResource($user->load('role'));
    }

    public function store(AccessRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->access->provision($request->user(), $request->validated('name'), $request->validated('role'))], 201);
    }

    public function regenerate(AccessRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->access->regenerate($request->user(), $user->id, $request->validated('reason'))]);
    }

    public function suspend(AccessRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->access->setStatus($request->user(), $user->id, 'suspended', $request->validated('reason'))]);
    }

    public function reactivate(AccessRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->access->setStatus($request->user(), $user->id, 'active', $request->validated('reason'))]);
    }

    public function sessions(User $user): JsonResponse
    {
        $tokens = $user->tokens()->where('expires_at', '>', now())->orderBy('id')->get(['id', 'name', 'created_at', 'last_used_at', 'expires_at']);

        return response()->json(['data' => $tokens]);
    }

    public function requestEmail(AccessRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->access->requestEmailChange($request->user(), $user->id, $request->validated('email'), $request->validated('reason'))], 201);
    }

    public function emailRequests(): JsonResponse
    {
        $page = DB::table('email_change_requests')->orderByDesc('id')->paginate(25);

        return response()->json(['data' => $page->getCollection()->map(fn ($row) => $this->access->emailRequestData($row)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function decideEmail(AccessRequest $request, int $change): JsonResponse
    {
        return response()->json(['data' => $this->access->decideEmailChange($request->user(), $change, $request->validated('decision'), $request->validated('reason'))]);
    }
}
