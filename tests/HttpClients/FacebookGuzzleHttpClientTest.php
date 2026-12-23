<?php
/**
 * Copyright 2017 Facebook, Inc.
 *
 * You are hereby granted a non-exclusive, worldwide, royalty-free license to
 * use, copy, modify, and distribute this software in source code or binary
 * form for use in connection with the web services and APIs provided by
 * Facebook.
 *
 * As with any software that integrates with the Facebook platform, your use
 * of this software is subject to the Facebook Developer Principles and
 * Policies [http://developers.facebook.com/policy/]. This copyright notice
 * shall be included in all copies or substantial portions of the software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL
 * THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
 * FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
 * DEALINGS IN THE SOFTWARE.
 *
 */

namespace Facebook\Tests\HttpClients;


use Facebook\Exceptions\FacebookSDKException;
use Facebook\Http\GraphRawResponse;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Mockery as m;
use Facebook\FacebookApp;
use Facebook\FacebookClient;
use Facebook\FacebookRequest;
use Facebook\HttpClients\FacebookGuzzleHttpClient;
use GuzzleHttp\Exception\RequestException;

class FacebookGuzzleHttpClientTest extends AbstractTestHttpClient
{

    protected Client $guzzleMock;

    protected FacebookGuzzleHttpClient $guzzleClient;

    protected function setUp(): void
    {
        $this->guzzleMock = m::mock(Client::class);
        $this->guzzleClient = new FacebookGuzzleHttpClient($this->guzzleMock);
    }

    public function testCanSendNormalRequest()
    {

        $body = Utils::streamFor($this->fakeRawBody);
        $response = new Response(200, $this->fakeHeadersAsArray, $body);

        $this->guzzleMock
            ->shouldReceive('request')
            ->once()
            ->with('GET', 'http://foo.com/', m::on(function ($arg) {

                // array_diff_assoc() will sometimes trigger error on child-arrays
                if (['X-foo' => 'bar'] !== $arg['headers']) {
                    return false;
                }
                unset($arg['headers']);

                if (array_diff_assoc($arg, [
                    'body'            => 'foo_body',
                    'timeout'         => 123,
                    'http_errors'     => false,
                    'connect_timeout' => 10,
                ])) {
                    return false;
                }

                return true;
            }))
            ->andReturn($response);

        $response = $this->guzzleClient->send('http://foo.com/', 'GET', 'foo_body', ['X-foo' => 'bar'], 123);

        $this->assertInstanceOf(GraphRawResponse::class, $response);
        $this->assertEquals($this->fakeRawBody, $response->getBody());
        $this->assertEquals($this->fakeHeadersAsArray, $response->getHeaders());
        $this->assertEquals(200, $response->getHttpResponseCode());
    }

    public function testThrowsExceptionOnClientError()
    {
        $this->expectException(FacebookSDKException::class);
        $request = new Request('GET', 'http://foo.com');

        $this->guzzleMock
            ->shouldReceive('request')
            ->once()
            ->with('GET', 'http://foo.com/', m::on(function ($arg) {

                // array_diff_assoc() will sometimes trigger error on child-arrays
                if ([] !== $arg['headers']) {
                    return false;
                }
                unset($arg['headers']);

                if (array_diff_assoc($arg, [
                    'body'            => 'foo_body',
                    'timeout'         => 60,
                    'http_errors'     => false,
                    'connect_timeout' => 10,
                ])) {
                    return false;
                }

                return true;
            }))
            ->andThrow(new RequestException('Foo', $request));

        $this->guzzleClient->send('http://foo.com/', 'GET', 'foo_body', [], 60);
    }

    /**
     * Sends through a real Guzzle client, so Guzzle validates the options and headers the SDK builds.
     */
    private function sendThroughGuzzle(Response|GuzzleException $answer, array &$history): GraphRawResponse
    {
        $stack = HandlerStack::create(new MockHandler([$answer]));
        $stack->push(Middleware::history($history));

        $request = new FacebookRequest(new FacebookApp('123', 'foo_secret'), 'foo_token', 'POST', '/me', ['foo' => 'bar'], 'foo_etag');
        list($url, $method, $headers, $body) = (new FacebookClient())->prepareRequestMessage($request);

        return (new FacebookGuzzleHttpClient(new Client(['handler' => $stack])))->send($url, $method, $body, $headers, 60);
    }

    public function testSendsAPreparedRequestThroughGuzzle()
    {
        $history = [];
        $response = $this->sendThroughGuzzle(new Response(200, ['Content-Type' => 'application/json'], '{"id":"1"}'), $history);

        $this->assertSame(200, $response->getHttpResponseCode());
        $this->assertSame('{"id":"1"}', $response->getBody());

        $sent = $history[0]['request'];
        $this->assertSame('POST', $sent->getMethod());
        $this->assertSame('foo_etag', $sent->getHeaderLine('If-None-Match'));
        $this->assertSame('application/x-www-form-urlencoded', $sent->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('foo=bar', (string)$sent->getBody());
        $this->assertSame(60, $history[0]['options']['timeout']);
    }

    public function testReturnsGraphErrorResponsesInsteadOfThrowing()
    {
        $history = [];
        $response = $this->sendThroughGuzzle(new Response(400, ['Content-Type' => 'application/json'], '{"error":{}}'), $history);

        $this->assertSame(400, $response->getHttpResponseCode());
        $this->assertSame('{"error":{}}', $response->getBody());
    }

    public function testConvertsConnectionFailures()
    {
        $this->expectException(FacebookSDKException::class);
        $this->expectExceptionMessage('Connection refused');

        $history = [];
        $this->sendThroughGuzzle(new ConnectException('Connection refused', new Request('POST', 'http://foo.com')), $history);
    }
}
