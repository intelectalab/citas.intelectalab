<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PlatformInbox\SiteChat;
use Illuminate\Http\Request;

class SiteChatController extends Controller
{
    private function token(Request $request): string
    {
        return (string) $request->header('X-Chat-Token');
    }

    public function index(Request $request)
    {
        return response()->json(['messages' => SiteChat::messages($this->token($request))])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $data = $request->validate(['text' => 'required|string|max:1000'], ['text.required' => 'Escribe tu mensaje.', 'text.max' => 'El mensaje es muy largo: hasta 1,000 letras.']);

        return response()->json(['messages' => SiteChat::post($this->token($request), trim(strip_tags($data['text'])))], 201)->header('Cache-Control', 'no-store');
    }
}
