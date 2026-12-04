<?php

use yii\web\ErrorHandler;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

final class FixtureJsonResponse extends Response
{
    public function jsonBody()
    {
        $this->prepare();
        if ($this->statusCode === 204 || $this->statusCode === 304) {
            if ($this->content !== '') throw new RuntimeException('Unexpected body on an empty response.');
            return null;
        }
        $type = strtolower(explode(';', $this->headers->get('Content-Type', ''))[0]);
        if ($type !== 'application/json') throw new RuntimeException("Expected JSON, got $type.");
        return json_decode($this->content, false, 512, JSON_THROW_ON_ERROR);
    }
}

final class FixtureErrorHandler extends ErrorHandler
{
    public function payload(HttpException $error): array
    {
        return $this->convertExceptionToArray($error);
    }
}

/** Dispatch into the current disposable application. Preserve action data for old domain assertions. */
function fixtureApiRequest(string $method, string $path, ?string $token, array $query = [], array $body = [], array $headers = []): array
{
    $app = Yii::$app;
    $app->user->setIdentity(null);
    $response = $app->response;
    $response->clear();
    $response->format = Response::FORMAT_JSON;
    $_SERVER['REQUEST_METHOD'] = $method;
    $request = $app->request;
    $request->headers->removeAll();
    $request->headers->set('Accept', 'application/json');
    foreach ($headers as $name => $value) $request->headers->set($name, $value);
    if ($token !== null) $request->headers->set('Authorization', 'Bearer ' . $token);
    $request->setPathInfo($path);
    $request->setQueryParams($query);
    $request->setBodyParams($body);
    $route = $app->urlManager->parseRequest($request);
    try {
        if ($route === false) throw new NotFoundHttpException('Page not found.');
        $data = $app->runAction($route[0], $route[1] + $query);
        $response->data = $data;
    } catch (HttpException $error) {
        $response->statusCode = $error->statusCode;
        $response->data = (new FixtureErrorHandler())->payload($error);
        $data = null;
    }
    if ($response->statusCode >= 500) throw new RuntimeException("$method $path returned {$response->statusCode}.");
    $json = $response->jsonBody();
    if (isset($error) && (!is_object($json) || ($json->status ?? null) !== $response->statusCode
        || !is_string($json->name ?? null) || !is_string($json->message ?? null) || !is_int($json->code ?? null))) {
        throw new RuntimeException("$method $path returned an invalid Yii error document.");
    }
    return [$response->statusCode, $data, $json];
}
