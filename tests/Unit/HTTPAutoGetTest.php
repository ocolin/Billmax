<?php

declare( strict_types = 1 );

namespace Ocolin\Billmax\Tests\Unit;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Ocolin\Billmax\Config;
use Ocolin\Billmax\Exceptions\ApiException;
use Ocolin\Billmax\HTTP;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class HTTPAutoGetTest extends TestCase
{
    /**
     * @var array<int, array<string, mixed>> Every request Guzzle made.
     */
    private array $history = [];


    /* HELPERS
    ----------------------------------------------------------------------------- */

    /**
     * @param list<GuzzleResponse> $queue Responses, in the order they are served.
     */
    private function makeHttp( array $queue ): HTTP
    {
        $this->history = [];

        $stack = HandlerStack::create( new MockHandler( $queue ) );
        $stack->push( Middleware::history( $this->history ) );

        return new HTTP(
            config: new Config(
                host:   'https://billmax.example.com:3100',
                auth:   'NONE',
                apiKey: 'abc123'
            ),
            client: new GuzzleClient([ 'handler' => $stack ])
        );
    }

    private function json( mixed $data, int $status = 200 ): GuzzleResponse
    {
        return new GuzzleResponse( status: $status, body: json_encode( $data ) );
    }

    private function requestAt( int $index ): RequestInterface
    {
        $request = $this->history[ $index ]['request'] ?? null;
        $this->assertInstanceOf( RequestInterface::class, $request );

        return $request;
    }


    /* GENERATION LOOKUP FAILS: PATCH IS NOT SENT
    ----------------------------------------------------------------------------- */

    public function testPatchOnMissingRecordReturnsTheNotFoundResponse(): void
    {
        $http = $this->makeHttp( [
            $this->json(
                [ 'errors' => [[ 'field' => 'id', 'error' => 'Ticket 4688091 not found' ]] ],
                404
            ),
        ] );

        $response = $http->request(
            path:   '/tickets/4688091',
            method: 'PATCH',
            body:   [ 'subject' => 'Updated' ]
        );

        $this->assertSame( 404, $response->status );
        $this->assertCount( 1, $this->history );
        $this->assertSame( 'GET', $this->requestAt( 0 )->getMethod() );
    }

    public function testPatchWhenLookupReturnsBadRequestReturnsThatResponse(): void
    {
        $http = $this->makeHttp( [
            $this->json( [ 'errors' => [[ 'field' => 'id', 'error' => 'bad id' ]] ], 400 ),
        ] );

        $response = $http->request(
            path:   '/tickets/abc',
            method: 'PATCH',
            body:   [ 'subject' => 'Updated' ]
        );

        $this->assertSame( 400, $response->status );
        $this->assertCount( 1, $this->history );
    }

    public function testErrorBodyIsPassedThroughToTheCaller(): void
    {
        $http = $this->makeHttp( [
            $this->json(
                [ 'errors' => [[ 'field' => 'id', 'error' => 'Ticket 1 not found' ]] ],
                404
            ),
        ] );

        $response = $http->request(
            path:   '/tickets/1',
            method: 'PATCH',
            body:   [ 'subject' => 'Updated' ]
        );

        $this->assertIsObject( $response->body );
        $this->assertSame( 'Ticket 1 not found', $response->body->errors[0]->error );
    }


    /* GENERATION LOOKUP SUCCEEDS BUT BODY IS UNUSABLE: THROWS
    ----------------------------------------------------------------------------- */

    public function testLookupWithoutGenerationThrows(): void
    {
        $http = $this->makeHttp( [ $this->json( [[ 'id' => 1 ]] ) ] );

        $this->expectException( ApiException::class );
        $this->expectExceptionMessage( 'No generation found' );

        $http->request(
            path:   '/tickets/1',
            method: 'PATCH',
            body:   [ 'subject' => 'Updated' ]
        );
    }

    public function testLookupWithEmptyArrayThrows(): void
    {
        $http = $this->makeHttp( [ $this->json( [] ) ] );

        $this->expectException( ApiException::class );
        $this->expectExceptionMessage( 'No generation found' );

        $http->request(
            path:   '/tickets/1',
            method: 'PATCH',
            body:   [ 'subject' => 'Updated' ]
        );
    }


    /* BASELINES: BEHAVIOR THAT MUST NOT CHANGE
    ----------------------------------------------------------------------------- */

    public function testPatchSendsTheFetchedGeneration(): void
    {
        $http = $this->makeHttp( [
            $this->json( [[ 'generation' => '2024-01-04 12:23:21' ]] ),
            $this->json( [[ 'id' => 1 ]] ),
        ] );

        $response = $http->request(
            path:   '/tickets/1',
            method: 'PATCH',
            body:   [ 'subject' => 'Updated' ]
        );

        $this->assertSame( 200, $response->status );
        $this->assertCount( 2, $this->history );
        $this->assertSame( 'GET',   $this->requestAt( 0 )->getMethod() );
        $this->assertSame( 'PATCH', $this->requestAt( 1 )->getMethod() );

        $sent = json_decode( (string)$this->requestAt( 1 )->getBody(), true );
        $this->assertIsArray( $sent );
        $this->assertSame( '2024-01-04 12:23:21', $sent['generation'] );
        $this->assertSame( 'Updated', $sent['subject'] );
    }

    public function testPatchWithAutoGetDisabledSkipsTheLookup(): void
    {
        $http = $this->makeHttp( [
            $this->json(
                [ 'errors' => [[ 'field' => 'id', 'error' => 'Ticket 1 not found' ]] ],
                404
            ),
        ] );

        $response = $http->request(
            path:    '/tickets/1',
            method:  'PATCH',
            body:    [ 'subject' => 'Updated' ],
            autoGet: false
        );

        $this->assertSame( 404, $response->status );
        $this->assertCount( 1, $this->history );
        $this->assertSame( 'PATCH', $this->requestAt( 0 )->getMethod() );
    }
}