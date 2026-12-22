<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Str;

class MoolreService
{

   public static function sendMessage(string  $phone, string $message){
        $response=Http::withHeaders([
            'X-API-VASKEY'=>config('services.moolre.api_vaskey'),
            'Content-Type'=>'application/json'
        ])->post(rtrim(config('services.moolre.api_url'), '/').'/open/sms/send',[
            'type'=>1,
            'senderid'=>config('services.moolre.senderid'),
            'network'=>"TELECEL",
            "messages"=>[
                [
                    'recipient'=>$phone,
                    'message'=>$message
                ]
            ],
            "ref"=>Str::random(16)
        ]);

        if(!$response->successful()){
            return  response()->json([
                'message'=>"Error"
            ]);
        }

        return $response;
    }

   /** @param array<int, array{recipient: string, message: string}> $messages */
   public static function sendMessages(array $messages): Response
   {
        return Http::withHeaders([
            'X-API-VASKEY' => config('services.moolre.api_vaskey'),
            'Content-Type' => 'application/json',
        ])->post(rtrim(config('services.moolre.api_url'), '/').'/open/sms/send', [
            'type' => 1,
            'senderid' => config('services.moolre.senderid'),
            'network' => 'TELECEL',
            'messages' => $messages,
        ]);
   }
}
