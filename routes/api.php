<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Only who the token belongs to (EA-1, S-11), never the whole user record.
Route::get('/user', function (Request $request) {
    return $request->user()->only(['id', 'name', 'email']);
})->middleware('auth:sanctum');
