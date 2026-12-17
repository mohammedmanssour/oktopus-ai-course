<?php

use Illuminate\Support\Facades\Broadcast;
use Modules\Users\Models\User;

/*
 * The broadcast channels of Oktopus. Oktopus broadcasts AI events only, and only to the admin panel (ADR 0016).
 *
 * A private channel needs an authorization: the client asks `POST /api/admin/broadcasting/auth` with its token,
 * and the callback of the channel decides. The route has the `admin-panel` middleware group, so each callback
 * gets an admin with a credential of the admin panel (ADR 0001). The callback decides which admin.
 */

/*
 * The channel of one admin: the events of the AI runs that this admin asked for, such as a draft answer. The
 * events hold the text of the draft answer and the tool results with the trips of a rider, so no other admin
 * and no other client listens.
 */
Broadcast::channel('admins.{adminId}', fn (User $user, int $adminId): bool => $user->id === $adminId);
