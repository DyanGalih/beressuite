<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('conversation.{cid}', function ($user, $cid) {
    return false;
});

Broadcast::channel('user.{uid}', function ($user, $uid) {
    return (int) $user->id === (int) $uid;
});

Broadcast::channel('company.{companyId}', function ($user, $companyId) {
    return $user->hasCompany($companyId)
        ? ['id' => $user->id, 'name' => $user->name]
        : false;
});
