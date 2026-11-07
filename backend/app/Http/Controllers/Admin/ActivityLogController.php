<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityLogResource;
use App\Models\ActivityLog;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ActivityLogController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return ActivityLogResource::collection(
            ActivityLog::query()->with('actor')->latest()->latest('id')->paginate(20),
        );
    }
}
