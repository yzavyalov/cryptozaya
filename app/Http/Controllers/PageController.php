<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class PageController extends Controller
{
    public function index()
    {
        if (auth()->check()) {
            return redirect()->route('cabinet');
        }

        return view('index');
    }

    public function cabinet()
    {
        return view('cabinet.index');
    }

    public function newUser()
    {
        return view('cabinet.new-user-form');
    }

    public function documentation()
    {
        return view('cabinet.documentation');
    }

    public function merchantMainWallet()
    {
        return view('cabinet.operations.main-merchant-wallets');
    }

}
