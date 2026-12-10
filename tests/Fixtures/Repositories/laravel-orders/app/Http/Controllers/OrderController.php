<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Routing\Controller;

class OrderController extends Controller
{
    public function index(): Collection
    {
        return Order::query()->with('user')->get();
    }
}
