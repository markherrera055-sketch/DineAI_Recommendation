<?php

namespace App\Http\Controllers;

use App\Http\Resources\ApplicationResource;
use Illuminate\Http\Request;

class OwnerApplicationController extends Controller
{
    /**
     * The signed-in owner's own application. Available whatever the account status,
     * so pending, rejected and suspended owners can see where they stand.
     */
    public function show(Request $request): ApplicationResource
    {
        return new ApplicationResource($request->user()->load('restaurant'));
    }
}
