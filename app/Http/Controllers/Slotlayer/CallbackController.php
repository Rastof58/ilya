<?php

namespace App\Http\Controllers\Slotlayer;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests; 
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Specialtactics\L5Api\Http\Controllers\RestfulController as BaseController;
use Illuminate\Http\Request;
use Validator;
use Illuminate\Support\Facades\Http;
use App\Models\Slotlayer\Gameoptions;
use App\Models\Slotlayer\GameoptionsParent;
use App\Models\Slotlayer\DemoSessions;
use App\Models\Slotlayer\CurrencyPrices;
use App\Models\Slotlayer\RegularSessions;
use App\Models\Slotlayer\AccessProfiles;
use App\Models\Slotlayer\GametransactionsLive;
use App\Models\Slotlayer\CallbackErrors;
use \Cache;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Dingo\Api\Routing\Helpers;
use Dingo\Api\Http\Response;
use Illuminate\Support\Facades\Crypt;

class CallbackController extends \App\Http\Controllers\Controller
{
    public static function createRandomVal($val) {
        $chars = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";
        srand((double)microtime() * 1000000);
        $i = 0;
        $pass = '';
        while ($i < $val) {
            $num = rand() % 64;
            $tmp = substr($chars, $num, 1);
            $pass = $pass . $tmp;
            $i++;
        }
        return $pass;
    }

    public static function encryptCasinoToken($plaintext, $password) 
     {
        //self::decryptCasinoToken(hex2bin($encryptedPID), $decryptID)
        $method = "AES-256-CBC";
        $key = hash('sha256', $password, true);
        $iv = openssl_random_pseudo_bytes(16);

        $ciphertext = openssl_encrypt($plaintext, $method, $key, OPENSSL_RAW_DATA, $iv);
        $hash = hash_hmac('sha256', $ciphertext . $iv, $key, true);

        return $iv . $hash . $ciphertext;
    }

   /**
     * @param balance return to dk slotmachine
     * @return \Illuminate\Http\JsonResponse
     */
    public function balanceDkTunnel(Request $request)
    {          
        $getUsername = $request['playerid'];
        $explodeUsername = explode('.', $getUsername);
        $currency = $explodeUsername[1];
        $extra_currency = $request['currency'];
        $playerId = $explodeUsername[2];
        $findoperator = Gameoptions::where('id', $explodeUsername[0])->first();
        $findoperatorParent = GameoptionsParent::where('apikey_parent', $findoperator->parent_key)->first();

        $baseurl = $findoperatorParent->callbackurl;
        $url = $baseurl.'/balance';
        $response = Http::get($url, [
            'type' => 'balance_request',
            'currency' => $currency,
            'playerid' => $playerId,
        ]);

        $http_code = $response->status();
        $responsecurl = json_decode($response, true); 

        if($http_code !== 200) {
            CallbackErrors::insertCallbackError($findoperator->parent_key, $findoperator->ownedBy, '500', 'Callback Error, please see request to see full URL. Http code: '.$http_code, $url);
        }
        if(isset($responsecurl['result'])) {
            return response()->json([
                'result' => ([
                    'balance' => floatval($responsecurl['result']['balance']),
                    'freegames' => 0,
                ]),
                'id' => 0,
                'jsonrpc' => '2.0'
            ])->setStatusCode(200);
        } else {
            CallbackErrors::insertCallbackError($findoperator->parent_key, $findoperator->ownedBy, '500', 'No array with balance response while status code still was 200.', $url);
        }
    }

   /**
     * @param result slotmachine
     * @return \Illuminate\Http\JsonResponse
     */
    public function result(Request $request)
    {
        $security_timestamp = $request['t'];
        $security_secret = 'oPPaManZDBigDick';
        $security_sign = $request['sign'];
        $transactionRef = $request['tx_id'];
        $checkSign = hash_hmac('md5', $security_timestamp.$transactionRef, $security_secret);
        
        if($security_sign !== $checkSign) {
            Log::critical('Weird callback coming in. '.$request);
            die(500);
        }

        $getUsername = $request['playerid'];
        $explodeUsername = explode('.', $getUsername);
        $currency = $explodeUsername[1];
        $extra_currency = $request['currency'];
        $playerId = $explodeUsername[2];
        $roundId = $request['roundid'];
        $final = $request['final'];
        $findoperator = Gameoptions::where('id', $explodeUsername[0])->first();
        $withdraw = intval($request['bet']);
        $bonusmode = $request['bonusmode'];
        $deposit = intval($request['win']);
        $gameId = $request['gameid'];
        $gameProvider = $request['gameprovider'];
        $concatProviderTransactionRef = $gameProvider.':'.$transactionRef;
        $findoperatorParent = GameoptionsParent::where('apikey_parent', $findoperator->parent_key)->first();
        //Create signature based on unix timestamp & operator's secret key
        $timestamp = time(); 
        $verifySign = hash_hmac('md5', $roundId.'-'.$timestamp, $findoperatorParent->operator_secret);

        if($findoperator->native_currency !== "USD") {
            $exchange = CurrencyPrices::cachedPrices($findoperator->native_currency);
        } else { 
            $exchange = 1.00;
        }

        $OperatorTransactions = GametransactionsLive::create([
            'casinoid' => $findoperator->id, 
            'currency' => $findoperator->native_currency, 
            'player' => $playerId, 
            'ownedBy' => $findoperator->ownedBy, 
            'bet' => $withdraw, 
            'win' => $deposit, 
            'access_profile' => $findoperatorParent->access_profile, 
            'gameid' => $gameId, 
            'txid' => $concatProviderTransactionRef, 
            'roundid' => $roundId, 
            'usd_exchange' => $exchange, 
            'callback_state' => '1', 
            'type' => 'external_game', 
            'rawdata' => '[]'
        ]);

        $baseurl = $findoperatorParent->callbackurl;

        if($final === "1") {
            $totalBet = $request['totalBet'];
            $totalWin = $request['totalWin'];
        } else {
            $totalBet = NULL;
            $totalWin = NULL;
        }
        $url = $baseurl.'/bet';
        $response = Http::post($url, [
            'type' => 'game_transaction',
            'currency' => $currency,
            'gameid' => $gameId,
            'gameprovider' => $gameProvider,
            'playerid' => $playerId,
            'roundid' => $roundId,
            'tx_id' => $concatProviderTransactionRef,
            'bet' => $withdraw,
            'win' => $deposit,
            'bonusmode' => $bonusmode,
            'final' => $final,
            't' => $timestamp,
            'sign' => $verifySign,
            'final' => $final,
            'totalBet' => $totalBet,
            'totalWin' => $totalWin,
        ]);

        $status = $response->status();
        $responsecurl = json_decode($response, true);

        if($status !== 200) {
            if($status !== 402) {
                if(isset($responsecurl['message'])) {
                    $operatorMessage = $responsecurl['message'];
                } else { $operatorMessage = 'n/a'; }
                $error = array('error' => 'Casino has indicated error. Main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url, 'txid' => $transactionRef, 'player' => $playerId);
                CallbackErrors::insertCallbackError($findoperator->parent_key, $findoperator->ownedBy, $status, 'Operator has returned an error. Operator message: '.$operatorMessage.'. Main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url.', txid '.$transactionRef.', player '.$playerId, $url);
                $OperatorTransactions->update(['callback_state' => 0, 'rawdata' => json_encode($error)]);
            }
        }

        if(isset($responsecurl['result'])) {
            $returnBalance = $responsecurl['result']['balance'];

            /* Below is if you wish to activate additional security by requesting each callback with a signature based on the balance returned & operator secret 

            if(isset($responsecurl['message'])) {
                $verifyReturnSignature = hash_hmac('md5', $returnBalance, $findoperatorParent->operator_secret);
                $returnSignature = $responsecurl['message'];
                if($verifyReturnSignature !== $returnSignature) {
                    $error = array('error' => 'Return signature hash incorrect. Main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url, 'txid' => $transactionRef, 'player' => $playerId);
                    CallbackErrors::insertCallbackError($findoperator->parent_key, $findoperator->ownedBy, '401', 'Return Signature Incorrect on callback, your return signature in message '.$returnSignature.' and expected '.$verifyReturnSignature.'. Main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url.', txid '.$transactionRef.', player '.$playerId, $url);
                    $OperatorTransactions->update(['callback_state' => 0, 'rawdata' => json_encode($error)]);
                  die(401);
               }
            } else {
                $error = array('error' => 'Return signature hash missing in message field. Main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url, 'txid' => $transactionRef, 'player' => $playerId);
                CallbackErrors::insertCallbackError($findoperator->parent_key, $findoperator->ownedBy, '401', 'Return signature hash completely missing in message field. Main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url.', txid '.$transactionRef.', player '.$playerId, $url);
                $OperatorTransactions->update(['callback_state' => 0, 'rawdata' => json_encode($error)]);
                   die(401);
            }
            */

            return response()->json([
                'result' => ([
                    'balance' => floatval($responsecurl['result']['balance']),
                    'freegames' => 0,
                ]),
                'id' => 0,
                'jsonrpc' => '2.0'
            ])->setStatusCode(200);

        } else {
            $error = array('error' => 'Error callback, main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url, 'txid' => $transactionRef, 'player' => $playerId);
            CallbackErrors::insertCallbackError($findoperator->parent_key, $findoperator->ownedBy, '500', 'Error callback, main apikey: '.$findoperatorParent->apikey_parent.', sub-operator id '.$findoperator->id.', operator callback url '.$url.', txid '.$transactionRef.', player '.$playerId, $url);
            $OperatorTransactions->update(['callback_state' => 0, 'rawdata' => json_encode($error)]);
        }
    }

   /**
     * @param result slotmachine
     * @return \Illuminate\Http\JsonResponse
     */
    public function testBalanceCallback(Request $request)
    {
            return response()->json([
                'result' => ([
                    'balance' => 100,
                    'freegames' => 0,
                ]),
                'id' => 0,
                'jsonrpc' => '2.0'
            ])->setStatusCode(200);
    }
}


