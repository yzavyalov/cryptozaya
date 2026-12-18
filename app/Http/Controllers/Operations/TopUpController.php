<?php
namespace App\Http\Controllers\Operations;
use App\Http\Controllers\Controller;
final class TopUpController extends Controller
{
    public function topupBalance()
    {
        abort(410,'Legacy balance operation disabled');
    }
}
