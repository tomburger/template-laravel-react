<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateUserRequest;
use App\Mail\VerifyEmailMailable;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function __construct(private readonly MailService $mailService)
    {
    }

    /**
     * List all users
     *
     * Get a list of all registered users. Admins, content managers, and owners can access this endpoint.
     *
     * @endpoint
     * @authenticated
     * @responseField users object[] List of users
     * @responseField users[].has_member boolean Whether the user has a member record.
     */
    public function index(): JsonResponse
    {
        $users = User::query()->select([
            'id',
            'name',
            'email',
            'is_admin',
            'is_content_manager',
            'is_community_manager',
            'is_pricing_manager',
            'is_deactivated',
            'email_verified_at',
            'created_at',
        ])->withExists(['member as has_member'])->get();

        return response()->json([
            'users' => $users,
        ], 200);
    }

    /**
     * Update user flags
     *
     * Update user access and account status flags. Only admins can access this endpoint.
     * An admin cannot remove their own admin status.
     *
     * @endpoint
     * @authenticated
     * @urlParam id integer required The user ID. Example: 1
     * @bodyParam is_admin boolean Set whether the user is an admin.
     * @bodyParam is_content_manager boolean Set whether the user is a content manager.
     * @bodyParam is_community_manager boolean Set whether the user is a community manager.
     * @bodyParam is_pricing_manager boolean Set whether the user is a pricing manager.
     * @bodyParam is_deactivated boolean Set whether the user is deactivated.
     * @responseField user object Updated user data
     * @responseField user.has_member boolean Whether the user has a member record.
     * @responseField message string Success message
     */
    public function update(UpdateUserRequest $request, int $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json([
                'message' => 'User not found',
            ], 404);
        }

        // Admin cannot remove their own admin status
        if ($request->user()->id === $user->id && $request->has('is_admin') && $request->boolean('is_admin') === false) {
            return response()->json([
                'message' => 'You cannot remove your own admin status',
                'code' => 'cannot_remove_own_admin',
            ], 403);
        }

        $data = $request->validated();
        $user->forceFill($data)->save();
        $updatedUser = $user->fresh();

        return response()->json([
            'user' => [
                'id' => $updatedUser->id,
                'name' => $updatedUser->name,
                'email' => $updatedUser->email,
                'is_admin' => $updatedUser->is_admin,
                'is_content_manager' => $updatedUser->is_content_manager,
                'is_community_manager' => $updatedUser->is_community_manager,
                'is_pricing_manager' => $updatedUser->is_pricing_manager,
                'is_deactivated' => $updatedUser->is_deactivated,
                'has_member' => $updatedUser->member()->exists(),
                'email_verified_at' => $updatedUser->email_verified_at,
                'created_at' => $updatedUser->created_at,
            ],
            'message' => 'User updated successfully',
        ], 200);
    }

    /**
     * Resend verification email for user (admin)
     *
     * Resend the verification email for a specific user by ID.
     * Only admins can access this endpoint.
     *
     * @endpoint
     * @authenticated
     * @urlParam id integer required The user ID. Example: 1
     * @responseField message string Success message
     */
    public function resendVerificationEmail(int $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json([
                'message' => 'User not found',
            ], 404);
        }

        if ($user->isEmailVerified()) {
            return response()->json([
                'message' => 'User email is already verified',
            ], 400);
        }

        $token = $user->generateEmailVerificationToken();
        $this->mailService->send($user->email, $user->name, new VerifyEmailMailable($user, $token));

        return response()->json([
            'message' => 'Verification email resent successfully',
        ], 200);
    }
}
