<?php
declare(strict_types=1);
namespace Tests\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/** Requests as a browser makes them: one cookie jar, real form tokens, and a fresh login check each time. */
trait Browser
{
    private string $address='192.0.2.10';

    /** Loads the form's page, then submits it with that page's token, as a browser would. */
    private function send(string $url,array $data,?string $from=null): TestResponse
    {
        $html=$this->page('get',$from??$url)->getContent();
        $token=preg_match('/name="_token" value="([^"]+)"/',$html,$m)===1?$m[1]:csrf_token();
        return $this->page('post',$url,$data+['_token'=>$token]);
    }

    private function page(string $method,string $url,array $data=[],array $server=[]): TestResponse
    {
        Auth::forgetGuards();
        view()->share('player',null);
        $response=$this->call($method,$url,$data,$this->prepareCookiesForRequest(),[],$server+['REMOTE_ADDR'=>$this->address]);
        $cookie=$response->getCookie(config('session.cookie'));
        if ($cookie!==null) { $this->withCookie($cookie->getName(),$cookie->getValue()); }
        return $response;
    }

    private function cookie(): string
    {
        return $this->defaultCookies[config('session.cookie')]??'';
    }
}
