<?php

namespace App\Http\Controllers;

use App\Http\Requests\AccessRequest;
use App\Http\Resources\AccessUserResource;
use App\Services\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private AccessService $access) {}

    public function login(AccessRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->access->login($request->validated('username'), $request->validated('password'))]);
    }

    public function setup(AccessRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->access->setup($request->validated('challenge_token'), $request->validated('email'), $request->validated('password'))]);
    }

    public function verify(AccessRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->access->verify($request->validated('challenge_token'), $request->validated('otp'))]);
    }

    public function resend(AccessRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->access->resend($request->validated('challenge_token'))]);
    }

    public function reset(AccessRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->access->resetPassword($request->validated('challenge_token'), $request->validated('password'))]);
    }

    public function me(Request $request): AccessUserResource
    {
        return new AccessUserResource($request->user()->load('role'));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->access->logout($request->user());

        return response()->json(['data' => ['logged_out' => true]]);
    }
}
