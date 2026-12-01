<?php

/**
 * OpenAI API Extension
 *
 * Copyright 2026 秋水之冰 <27206617@qq.com>
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 * http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace Nervsys\Ext;

use Nervsys\Core\Factory;

class libOpenAI extends Factory
{
    public \Shmop  $shmop;
    public libHttp $httpNormal;
    public libHttp $httpStream;

    public string $org_id     = '';
    public string $api_url    = '';
    public string $api_key    = '';
    public string $api_model  = '';
    public string $end_marker = '';
    public string $sse_buffer = '';

    public array $model_params = [
        'max_completion_tokens' => 32768,
        'temperature'           => 1.0,
        'min_p'                 => 0,
        'top_p'                 => 0.95,
        'top_k'                 => 40,
        'frequency_penalty'     => 0,
        'presence_penalty'      => 1,
        'repetition_penalty'    => 1,
        'stop'                  => [
            '<|im_end|>',
            '<|endoftext|>',
        ]
    ];

    public array $stream_callbacks = [];

    /**
     * Constructor
     *
     * @param string $api_url    API base URL
     * @param string $api_key    API key
     * @param string $user_agent User-Agent string
     */
    public function __construct(string $api_url, string $api_key, string $user_agent = '')
    {
        $this->api_url = rtrim($api_url, '/');
        $this->api_key = $api_key;

        if ('' === $user_agent) {
            $user_agent = 'Nervsys/OpenAI';
        }

        // Create two independent libHttp instances with different User-Agent and timeout
        $this->httpNormal = new libHttp($user_agent, 600);
        $this->httpStream = new libHttp($user_agent . '/StreamWrapper', 600);

        // Configure common headers for both instances
        $this->configure($this->httpNormal);
        $this->configure($this->httpStream);

        $this->shmop = $this->openShmop(getmypid());

        unset($api_url, $api_key, $user_agent);
    }

    /**
     * Add customer headers to both Normal/Stream instances
     *
     * @param array $headers
     *
     * @return $this
     */
    public function addHeader(array $headers): static
    {
        foreach ($headers as $key => $value) {
            $this->httpNormal->addHeader([$key => $value]);
            $this->httpStream->addHeader([$key => $value]);
        }

        unset($headers);
        return $this;
    }

    /**
     * Set organization ID
     *
     * @param string $org_id
     *
     * @return $this
     */
    public function setOrgId(string $org_id): static
    {
        $this->org_id = $org_id;

        $this->configure($this->httpNormal);
        $this->configure($this->httpStream);

        unset($org_id);
        return $this;
    }

    /**
     * Set model
     *
     * @param string $model
     *
     * @return $this
     */
    public function setApiModel(string $model): static
    {
        $this->api_model = $model;

        unset($model);
        return $this;
    }

    /**
     * Set model max_completion_tokens
     *
     * @param int $max_completion_tokens
     *
     * @return $this
     */
    public function setMaxTokens(int $max_completion_tokens): static
    {
        $this->model_params['max_completion_tokens'] = $max_completion_tokens;

        unset($max_completion_tokens);
        return $this;
    }

    /**
     * Set model temperature (float value)
     *
     * @param float $temperature
     *
     * @return $this
     */
    public function setTemperature(float $temperature): static
    {
        $this->model_params['temperature'] = $temperature;

        unset($temperature);
        return $this;
    }

    /**
     * Set timeout (seconds) for both instances
     *
     * @param int $timeout
     * @param int $connect_timeout
     * @param int $low_speed_limit
     * @param int $low_speed_time
     *
     * @return $this
     */
    public function setTimeout(int $timeout, int $connect_timeout = 10, int $low_speed_limit = 1, int $low_speed_time = 60): static
    {
        $this->httpNormal->setTimeout($timeout, $connect_timeout, $low_speed_limit, $low_speed_time);
        $this->httpStream->setTimeout($timeout, $connect_timeout, $low_speed_limit, $low_speed_time);

        unset($timeout, $connect_timeout, $low_speed_limit, $low_speed_time);
        return $this;
    }

    /**
     * @param string $end_marker
     *
     * @return $this
     */
    public function setEndMarker(string $end_marker): static
    {
        $this->end_marker = $end_marker;

        unset($end_marker);
        return $this;
    }

    /**
     * Set model parameters
     *
     * @param array $params
     *
     * @return $this
     */
    public function setModelParams(array $params): static
    {
        $this->model_params = $params;

        unset($params);
        return $this;
    }

    /**
     * Get model parameters
     *
     * @return array
     */
    public function getModelParams(): array
    {
        return $this->model_params;
    }

    /**
     * @param int $pid
     *
     * @return \Shmop
     */
    public function openShmop(int $pid): \Shmop
    {
        $key = crc32($pid) & 0x7FFFFFFF;

        $shmop = shmop_open($key, 'c', 0644, 1);
        if (false === $shmop) {
            throw new \RuntimeException('Failed to create shared memory');
        }

        register_shutdown_function(
            function () use ($shmop): void
            {
                shmop_delete($shmop);
            }
        );

        unset($pid, $key);
        return $shmop;
    }

    /**
     * Abort stream output
     *
     * @param int $pid
     *
     * @return libOpenAI
     */
    public function abortStream(int $pid): static
    {
        shmop_write($this->openShmop($pid), "\x01", 0);

        unset($pid);
        return $this;
    }

    /**
     * Resume stream output
     *
     * @param int $pid
     *
     * @return libOpenAI
     */
    public function resumeStream(int $pid): static
    {
        shmop_write($this->openShmop($pid), "\x00", 0);

        unset($pid);
        return $this;
    }

    /**
     * List available models (GET request)
     *
     * @return array  Parsed JSON array with 'success' key
     * @throws \ReflectionException
     */
    public function listModels(): array
    {
        $response  = $this->httpNormal->setHttpMethod('GET')->fetch($this->api_url . '/v1/models');
        $json_data = json_decode($response, true);

        if (is_array($json_data)) {
            if (isset($json_data['data'])) {
                $result = [
                    'status' => 'success',
                    'data'   => $json_data['data']
                ];
            } else {
                $result = [
                    'status' => 'error',
                    'error'  => $json_data['error'] ?? $json_data,
                ];
            }
        } else {
            $result = [
                'status' => 'error',
                'error'  => $response
            ];
        }

        unset($response, $json_data);
        return $result;
    }

    /**
     * Create embeddings
     *
     * @param string $input
     * @param string $model
     *
     * @return array  Parsed JSON array with 'success' key
     * @throws \ReflectionException
     */
    public function createEmbedding(string $input, string $model): array
    {
        $result = $this->sendRequest(
            '/v1/embeddings',
            [
                'input' => $input,
                'model' => $model
            ]
        );

        unset($input, $model);
        return $result;
    }

    /**
     * Create image generation (POST /v1/images/generations)
     *
     * @param string $prompt  Text description of the desired image(s)
     * @param string $model   Model name ('dall-e-3', 'gpt-image-2', etc)
     * @param array  $options Additional parameters: n, size, quality, style, response_format, user, etc.
     *
     * @return array Parsed JSON array with 'success' key
     * @throws \ReflectionException
     */
    public function createImage(string $prompt, string $model, array $options = []): array
    {
        $payload = ['prompt' => $prompt, 'model' => $model];
        $payload = array_merge($payload, $options);
        $result  = $this->sendRequest('/v1/images/generations', $payload);

        unset($prompt, $model, $options, $payload);
        return $result;
    }

    /**
     * Create image edit (POST /v1/images/edits)
     *
     * @param array  $images  Path to the image files to edit
     * @param string $prompt  Text description of the desired edit
     * @param string $model   Model name ('dall-e-3', 'gpt-image-2', etc)
     * @param string $mask    Mask image (optional, image path)
     * @param array  $options Additional parameters: n, size, response_format, user, etc.
     *
     * @return array Parsed JSON array with 'success' key
     * @throws \ReflectionException
     */
    public function editImage(array $images, string $prompt, string $model, string $mask = '', array $options = []): array
    {
        $files = [];

        foreach ($images as $image) {
            if ('' === $image || !is_file($image) || !is_readable($image)) {
                throw new \RuntimeException('Image file does not exist or is not readable: ' . $image);
            }

            $files[] = ['image', $image];
        }

        if ('' !== $mask && is_file($mask) && is_readable($mask)) {
            $files[] = ['mask', $mask];
        }

        if ([] === $files) {
            throw new \RuntimeException('No image files uploaded.');
        }

        $payload = ['prompt' => $prompt, 'model' => $model];
        $payload = array_merge($payload, $options);

        $result = $this->sendRequest('/v1/images/edits', $payload, $files);

        unset($images, $prompt, $model, $mask, $options, $files, $image, $payload);
        return $result;
    }

    /**
     * Chat completions (POST /v1/chat/completions)
     *
     * @param array         $messages     List of messages (role/content pairs)
     * @param string        $system       System prompt (string content)
     * @param string        $model        Model name (optional, uses default if empty)
     * @param array         $options      Additional parameters (temperature, max_completion_tokens, tools, etc.)
     * @param callable|null $callback     Stream callback (if provided, enables streaming)
     * @param string        $callback_key Unique key for callback (auto‑generated if empty)
     *
     * @return array Parsed JSON array with 'success' key (empty when streaming)
     * @throws \ReflectionException
     */
    public function completions(
        array         $messages,
        string        $system = '',
        string        $model = '',
        array         $options = [],
        callable|null $callback = null,
        string        $callback_key = ''
    ): array
    {
        if ('' !== $system) {
            array_unshift(
                $messages,
                [
                    'role'    => 'system',
                    'content' => $system
                ]
            );
        }

        $payload = array_merge(
            $this->model_params,
            $options,
            [
                'model'    => '' === $model ? $this->api_model : $model,
                'messages' => $messages,
                'stream'   => null !== $callback,
            ]
        );

        $result = [];

        if (null !== $callback) {
            $key = '' !== $callback_key ? $callback_key : 'completions_stream_' . uniqid('', true);

            $this->stream_callbacks[$key] = $callback;
            $this->sendStream('/v1/chat/completions', $payload);

            unset($this->stream_callbacks[$key], $key);
        } else {
            $result = $this->sendRequest('/v1/chat/completions', $payload);
        }

        unset($messages, $system, $model, $options, $callback, $callback_key, $payload);
        return $result;
    }

    /**
     * Responses API (POST /v1/responses)
     *
     * @param array         $input        Input messages or text (structure depends on API)
     * @param string        $instructions instructions (string content)
     * @param string        $model        Model name (optional, uses default if empty)
     * @param array         $options      Additional parameters (temperature, max_completion_tokens, tools, etc.)
     * @param callable|null $callback     Stream callback (if provided, enables streaming)
     * @param string        $callback_key Unique key for callback (auto‑generated if empty)
     *
     * @return array Parsed JSON array with 'success' key (empty when streaming)
     * @throws \ReflectionException
     */
    public function responses(
        array         $input,
        string        $instructions = '',
        string        $model = '',
        array         $options = [],
        callable|null $callback = null,
        string        $callback_key = ''
    ): array
    {
        $payload = array_merge(
            $this->model_params,
            $options,
            [
                'model'  => '' === $model ? $this->api_model : $model,
                'input'  => $input,
                'stream' => null !== $callback,
            ]
        );

        if ('' !== $instructions) {
            $payload['instructions'] = $instructions;
        }

        $result = [];

        if (null !== $callback) {
            $key = '' !== $callback_key ? $callback_key : 'responses_stream_' . uniqid('', true);

            $this->stream_callbacks[$key] = $callback;
            $this->sendStream('/v1/responses', $payload);

            unset($this->stream_callbacks[$key], $key);
        } else {
            $result = $this->sendRequest('/v1/responses', $payload);
        }

        unset($input, $instructions, $model, $options, $callback, $callback_key, $payload);
        return $result;
    }

    /**
     * Messages API (POST /v1/messages) – Assistants
     *
     * @param array         $message      Single message (role/content)
     * @param string        $system       System prompt (string content)
     * @param string        $model        Model name (optional, uses default if empty)
     * @param array         $options      Additional parameters (thread_id, temperature, etc.)
     * @param callable|null $callback     Stream callback (if provided, enables streaming)
     * @param string        $callback_key Unique key for callback (auto‑generated if empty)
     *
     * @return array Parsed JSON array with 'success' key (empty when streaming)
     * @throws \ReflectionException
     */
    public function messages(
        array         $message,
        string        $system = '',
        string        $model = '',
        array         $options = [],
        callable|null $callback = null,
        string        $callback_key = ''
    ): array
    {
        $payload = array_merge(
            $this->model_params,
            $options,
            [
                'model'   => '' === $model ? $this->api_model : $model,
                'message' => $message,
                'stream'  => null !== $callback,
            ]
        );

        if ('' !== $system) {
            $payload['system'] = $system;
        }

        $result = [];

        if (null !== $callback) {
            $key = '' !== $callback_key ? $callback_key : 'messages_stream_' . uniqid('', true);

            $this->stream_callbacks[$key] = $callback;
            $this->sendStream('/v1/messages', $payload);

            unset($this->stream_callbacks[$key], $key);
        } else {
            $result = $this->sendRequest('/v1/messages', $payload);
        }

        unset($message, $system, $model, $options, $callback, $callback_key, $payload);
        return $result;
    }

    /**
     * Send a normal (non-stream) request and return parsed JSON array with 'success' key
     *
     * @param string $endpoint
     * @param array  $payload
     * @param array  $files
     * @param string $method
     *
     * @return array  Array with 'success' key (true = parsed data, false = error)
     * @throws \ReflectionException
     */
    public function sendRequest(string $endpoint, array $payload, array $files = [], string $method = 'POST'): array
    {
        $this->httpNormal->setHttpMethod($method);

        if ([] !== $payload) {
            $this->httpNormal->addData($payload);
        }

        if ([] !== $files) {
            $this->httpNormal->setContentType(libHttp::CONTENT_TYPE_FORM_DATA);

            foreach ($files as $values) {
                $this->httpNormal->addFile(...$values);
            }

            unset($values);
        } else {
            $this->httpNormal->setContentType(libHttp::CONTENT_TYPE_JSON);
        }

        $response  = $this->httpNormal->fetch($this->api_url . $endpoint);
        $json_data = json_decode($response, true);

        if (is_array($json_data)) {
            if (isset($json_data['data'])) {
                $result = [
                    'status' => 'success',
                    'data'   => $json_data['data']
                ];
            } else {
                $result = [
                    'status' => 'error',
                    'error'  => $json_data['error'] ?? $json_data,
                ];
            }
        } else {
            $result = [
                'status' => 'error',
                'error'  => $response
            ];
        }

        unset($endpoint, $payload, $files, $method, $response, $json_data);
        return $result;
    }

    /**
     * Send a stream request using libHttp with callback
     *
     * @param string $endpoint
     * @param array  $payload
     *
     * @return void
     * @throws \ReflectionException
     */
    public function sendStream(string $endpoint, array $payload): void
    {
        $this->sse_buffer = '';

        $this->httpStream->setContentType(libHttp::CONTENT_TYPE_JSON);
        $this->httpStream->setHttpMethod('POST');
        $this->httpStream->addData($payload);

        $this->httpStream->setStreamCallback(
            function (\CurlHandle $cURL_handle, string $chunk): int
            {
                return $this->handleStreamChunk($chunk);
            }
        );

        $this->httpStream->fetch($this->api_url . $endpoint);

        if ('' !== $this->httpStream->curl_error) {
            $this->handleStreamChunk(
                json_encode([
                    'error'     => $this->httpStream->curl_error,
                    'http_code' => $this->httpStream->curl_info['http_code']
                ], JSON_FORMAT)
            );
        }

        $this->httpStream->removeStreamCallback();

        unset($endpoint, $payload);
    }

    /**
     * Configure a libHttp instance with common headers
     *
     * @param libHttp $http
     *
     * @return void
     */
    private function configure(libHttp $http): void
    {
        if ('' !== $this->api_key) {
            $http->addHeader(['Authorization' => 'Bearer ' . $this->api_key]);
        }

        if ('' !== $this->org_id) {
            $http->addHeader(['OpenAI-Organization' => $this->org_id]);
        }

        unset($http);
    }

    /**
     * Process a chunk of stream data: extract SSE lines, parse JSON, pass to callbacks.
     *
     * @param string $chunk
     *
     * @return int
     */
    private function handleStreamChunk(string $chunk): int
    {
        $length = strlen($chunk);

        if (!str_starts_with($chunk, 'data: ')) {
            $data = json_decode(trim($chunk), true);

            if (is_array($data) && isset($data['error'])) {
                $this->sse_buffer = '';
                $data['status']   = 'error';
                $this->callStreamCallbacks($data, true);

                unset($data);
                return $length;
            }

            unset($data);
        }

        $this->sse_buffer .= $chunk;

        while (false !== ($event_end = strpos($this->sse_buffer, "\n\n"))) {
            if ("\x01" === shmop_read($this->shmop, 0, 1)) {
                $this->sse_buffer = '';
                $this->callStreamCallbacks(['status' => 'aborted'], true);
                unset($chunk, $event_end, $sse_event, $data_pos, $data_line, $data);
                return 0;
            }

            $sse_event        = substr($this->sse_buffer, 0, $event_end);
            $this->sse_buffer = substr($this->sse_buffer, $event_end + 2);
            $this->sse_buffer = ltrim($this->sse_buffer, "\r\n");

            $data_pos = strpos($sse_event, 'data: ');

            if (false === $data_pos) {
                continue;
            }

            $data_line = substr($sse_event, $data_pos + 6);
            $data_line = rtrim($data_line, "\r\n");

            if ($data_line === $this->end_marker) {
                $this->callStreamCallbacks([], true);
                $this->sse_buffer = '';

                unset($chunk, $event_end, $sse_event, $data_pos, $data_line);
                return $length;
            }

            $data = json_decode($data_line, true);

            if (is_array($data)) {
                $data['status'] = 'success';
                $this->callStreamCallbacks($data, false);

                if (isset($data['type']) && $data['type'] === $this->end_marker) {
                    $this->callStreamCallbacks([], true);
                    $this->sse_buffer = '';
                    break;
                }
            } else {
                $this->callStreamCallbacks([
                    'status' => 'error',
                    'error'  => $data_line
                ], false);
            }
        }

        unset($chunk, $event_end, $sse_event, $data_pos, $data_line, $data);
        return $length;
    }

    /**
     * Trigger all registered stream callbacks
     *
     * @param array $data     Parsed data with 'success' key (or empty array when finished)
     * @param bool  $finished True on stream end
     *
     * @return void
     */
    private function callStreamCallbacks(array $data, bool $finished): void
    {
        foreach ($this->stream_callbacks as $key => $callback) {
            call_user_func($callback, $key, $data, $finished);
        }

        unset($data, $finished, $key, $callback);
    }
}