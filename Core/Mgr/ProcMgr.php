<?php

/**
 * Proc Manager library
 *
 * Copyright 2016-2023 Jerry Shaw <jerry-shaw@live.com>
 * Copyright 2016-2026 秋水之冰 <27206617@qq.com>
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

namespace Nervsys\Core\Mgr;

use Nervsys\Core\Factory;
use Nervsys\Core\Lib\Caller;
use Nervsys\Core\Lib\Error;
use Nervsys\Core\Lib\Router;

class ProcMgr extends Factory
{
    const P_STDIN  = 1;
    const P_STDOUT = 2;
    const P_STDERR = 4;

    const WORKER_NORMAL = '/' . __CLASS__ . '/worker';
    const WORKER_STREAM = '/' . __CLASS__ . '/workerStream';

    public Error $error;

    public int $read_seconds        = 0;
    public int $read_microseconds   = 50000;
    public int $proc_max_executions = 2000;

    public string $argv_end_char  = "\n";
    public string $ipc_descriptor = 'pipe';

    public string|null $work_dir = null;

    protected array $command = [];

    protected array $proc_pid    = [];
    protected array $proc_idle   = [];
    protected array $proc_status = [];

    protected array $proc_stdin   = [];
    protected array $proc_stdout  = [];
    protected array $proc_stderr  = [];
    protected array $proc_process = [];

    protected array $proc_job_done   = [];
    protected array $proc_job_await  = [];
    protected array $proc_callbacks  = [];
    protected array $proc_end_marker = [];

    /**
     * @throws \ReflectionException
     */
    public function __construct(string $descriptor = 'pipe')
    {
        $this->error          = Error::new();
        $this->ipc_descriptor = $descriptor;

        unset($descriptor);
    }

    /**
     * @param array $command
     *
     * @return $this
     */
    public function command(array $command): static
    {
        $this->command = $command;

        unset($command);
        return $this;
    }

    /**
     * @param string $end_char
     *
     * @return $this
     */
    public function setArgvEndChar(string $end_char): static
    {
        $this->argv_end_char = $end_char;

        unset($end_char);
        return $this;
    }

    /**
     * @param string $working_path
     *
     * @return $this
     */
    public function setWorkDir(string $working_path): static
    {
        $this->work_dir = $working_path;

        unset($working_path);
        return $this;
    }

    /**
     * @param int      $seconds
     * @param int|null $microseconds
     *
     * @return $this
     */
    public function readAt(int $seconds, int|null $microseconds = null): static
    {
        $this->read_seconds      = $seconds;
        $this->read_microseconds = $microseconds;

        unset($seconds, $microseconds);
        return $this;
    }

    /**
     * Run command in single process
     *
     * @param int $idx
     *
     * @return int
     * @throws \Exception
     */
    public function run(int $idx = 0): int
    {
        if (isset($this->proc_process[$idx])) {
            return $this->run(++$idx);
        }

        $this->proc_process[$idx] = false;

        try {
            $proc = proc_open(
                $this->command,
                [
                    [$this->ipc_descriptor, 'rb'],
                    [$this->ipc_descriptor, 'wb'],
                    [$this->ipc_descriptor, 'wb']
                ],
                $pipes,
                $this->work_dir,
                getenv()
            );

            if (!is_resource($proc)) {
                throw new \Exception('Failed to open "' . $this->getCmd() . '"', E_USER_ERROR);
            }
        } catch (\Throwable $throwable) {
            unset($this->proc_process[$idx]);
            throw new \Exception($throwable->getMessage(), E_USER_ERROR);
        }

        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        stream_set_write_buffer($pipes[0], 0);
        stream_set_write_buffer($pipes[1], 0);
        stream_set_write_buffer($pipes[2], 0);

        $this->proc_idle['P' . $idx] = $idx;

        $this->proc_pid[$idx]    = proc_get_status($proc)['pid'];
        $this->proc_status[$idx] = self::P_STDIN | self::P_STDOUT | self::P_STDERR;

        $this->proc_stdin[$idx]   = $pipes[0];
        $this->proc_stdout[$idx]  = $pipes[1];
        $this->proc_stderr[$idx]  = $pipes[2];
        $this->proc_process[$idx] = $proc;

        $this->proc_job_done[$idx]   = 0;
        $this->proc_job_await[$idx]  = 0;
        $this->proc_callbacks[$idx]  = [];
        $this->proc_end_marker[$idx] = [];

        register_shutdown_function([$this, 'close'], $idx);

        unset($proc, $pipes);
        return $idx;
    }

    /**
     * Run command in multi-processes (Worker Load Balance)
     *
     * @param int $run_proc
     * @param int $max_executions
     *
     * @return $this
     * @throws \Exception
     */
    public function runMP(int $run_proc = 8, int $max_executions = 2000): static
    {
        $this->proc_max_executions = $max_executions;

        for ($i = 0; $i < $run_proc; ++$i) {
            $this->run($i);
        }

        unset($run_proc, $max_executions, $i);
        return $this;
    }

    /**
     * @return string
     */
    public function getCmd(): string
    {
        return implode(' ', $this->command);
    }

    /**
     * @param int $idx
     *
     * @return int
     */
    public function getPid(int $idx = 0): int
    {
        return $this->proc_pid[$idx];
    }

    /**
     * @param int    $idx
     * @param string ...$pipes
     *
     * @return array
     */
    public function getProc(int $idx = 0, string ...$pipes): array
    {
        $context = [];

        foreach ($pipes as $pipe) {
            $context[$pipe] = $this->{'proc_' . $pipe}[$idx];
        }

        unset($idx, $pipes, $pipe);
        return $context;
    }

    /**
     * @param int $idx
     *
     * @return int
     */
    public function getStatus(int $idx = 0): int
    {
        if (0 === ($this->proc_status[$idx] ?? 0)) {
            return 0;
        }

        if ('Unknown' === get_resource_type($this->proc_process[$idx])) {
            $this->close($idx);
            return 0;
        }

        if ($this->proc_job_done[$idx] >= $this->proc_max_executions) {
            if (0 === $this->proc_job_await[$idx]) {
                $this->proc_status[$idx] = 0;
                return 0;
            }

            if (self::P_STDIN === ($this->proc_status[$idx] & self::P_STDIN)) {
                $this->proc_status[$idx] &= ~self::P_STDIN;
            }
        }

        $proc_status = proc_get_status($this->proc_process[$idx]);

        if (!$proc_status['running'] && self::P_STDIN === ($this->proc_status[$idx] & self::P_STDIN)) {
            $this->proc_status[$idx] &= ~self::P_STDIN;
        }

        $this->syncProcStatus($idx, self::P_STDOUT, $proc_status['running'], stream_get_meta_data($this->proc_stdout[$idx]));
        $this->syncProcStatus($idx, self::P_STDERR, $proc_status['running'], stream_get_meta_data($this->proc_stderr[$idx]));

        unset($proc_status);
        return $this->proc_status[$idx];
    }

    /**
     * @param int $idx
     *
     * @return void
     * @throws \Exception
     */
    public function keepAlive(int $idx = 0): void
    {
        if (0 === $this->getStatus($idx)) {
            $this->close($idx);
            $this->run($idx);
        }

        unset($idx);
    }

    /**
     * @param int    $idx
     * @param string $content
     * @param int    $timeout
     *
     * @return void
     */
    public function writeProc(int $idx, string $content, int $timeout = 10): void
    {
        $read     = $except = null;
        $written  = 0;
        $content  .= $this->argv_end_char;
        $length   = strlen($content);
        $deadline = time() + $timeout;

        while ($written < $length) {
            $result = fwrite($this->proc_stdin[$idx], substr($content, $written));

            if (false === $result) {
                throw new \RuntimeException('Broken pipe #' . $idx . ' (' . $written . '/' . $length . ')');
            }

            if (0 === $result) {
                $remain = $deadline - time();

                if (0 >= $remain) {
                    throw new \RuntimeException('Timeout reached on #' . $idx . ' (' . $written . '/' . $length . ')');
                }

                $write  = [$this->proc_stdin[$idx]];
                $select = stream_select($read, $write, $except, $remain);

                if (false === $select) {
                    throw new \RuntimeException('Select failed on #' . $idx . ' (' . $written . '/' . $length . ')');
                }
                if (0 === $select) {
                    throw new \RuntimeException('Select timeout on #' . $idx . ' (' . $written . '/' . $length . ')');
                }

                continue;
            }

            $written += $result;
        }

        fflush($this->proc_stdin[$idx]);
        unset($idx, $content, $timeout, $read, $except, $written, $length, $deadline, $result, $remain, $write, $select);
    }

    /**
     * @param int    $idx
     * @param string $pipe_name
     *
     * @return string
     */
    public function readProc(int $idx, string $pipe_name = 'stdout'): string
    {
        $proc_pipe = 'proc_' . $pipe_name;
        $content   = fgets($this->$proc_pipe[$idx]);

        unset($idx, $pipe_name, $proc_pipe);
        return $content;
    }

    /**
     * @param string        $job_argv
     * @param callable|null $stdout_callback
     * @param callable|null $stderr_callback
     * @param string        $end_marker
     *
     * @return self
     * @throws \ReflectionException
     * @throws \Exception
     */
    public function putJob(string $job_argv, callable|null $stdout_callback = null, callable|null $stderr_callback = null, string $end_marker = ''): static
    {
        $idx     = $this->getIdleProcIdx();
        $content = $job_argv . $this->argv_end_char;
        $written = fwrite($this->proc_stdin[$idx], $content);

        if (false === $written || $written < strlen($content)) {
            $this->close($idx);
            $this->run($idx);
            throw new \RuntimeException('Failed to write job or partial write job to proc stdin');
        }

        array_unshift($this->proc_end_marker[$idx], $end_marker);
        array_unshift($this->proc_callbacks[$idx], [$stdout_callback, $stderr_callback]);

        $this->proc_job_await[$idx] = 1;

        unset($job_argv, $stdout_callback, $stderr_callback, $end_marker, $idx, $content, $written);
        return $this;
    }

    /**
     * @return void
     * @throws \ReflectionException
     */
    public function awaitJobs(): void
    {
        while (in_array(1, $this->proc_job_await, true)) {
            $this->readIPC();
        }
    }

    /**
     * @param int           $idx
     * @param callable|null $stdout_callback
     * @param callable|null $stderr_callback
     * @param callable|null ...$other_callbacks
     *
     * @return int
     * @throws \ReflectionException
     */
    public function awaitProc(int $idx, callable|null $stdout_callback = null, callable|null $stderr_callback = null, callable|null ...$other_callbacks): int
    {
        while (0 < $this->getStatus($idx)) {
            foreach ($other_callbacks as $callback) {
                try {
                    $argv = call_user_func($callback);

                    if (is_string($argv) && '' !== $argv) {
                        fwrite($this->proc_stdin[$idx], $argv . $this->argv_end_char);
                    }
                } catch (\Throwable $throwable) {
                    $this->error->exceptionHandler($throwable, false, false);
                    unset($throwable);
                }
            }

            $this->readIPC($stdout_callback, $stderr_callback);
        }

        $status    = proc_get_status($this->proc_process[$idx]);
        $exit_code = !$status['running'] ? $status['exitcode'] : -1;

        $this->close($idx);

        unset($idx, $stdout_callback, $stderr_callback, $other_callbacks, $callback, $argv, $status);
        return $exit_code;
    }

    /**
     * @param int $idx
     *
     * @return void
     */
    public function close(int $idx = 0): void
    {
        if (isset($this->proc_stdin[$idx]) && is_resource($this->proc_stdin[$idx])) {
            fclose($this->proc_stdin[$idx]);
        }

        foreach (['proc_stdout', 'proc_stderr'] as $pipe_name) {
            if (!isset($this->$pipe_name[$idx]) || !is_resource($this->$pipe_name[$idx])) {
                continue;
            }

            $timeout = 30;
            stream_set_blocking($this->$pipe_name[$idx], false);

            while (0 < $timeout) {
                $data = fread($this->$pipe_name[$idx], 8192);

                if (false === $data || feof($this->$pipe_name[$idx])) {
                    break;
                }

                if ('' === $data) {
                    usleep(100000);
                    --$timeout;
                    continue;
                }

                $timeout = 30;
            }

            fclose($this->$pipe_name[$idx]);
        }

        if (isset($this->proc_process[$idx]) && is_resource($this->proc_process[$idx])) {
            proc_terminate($this->proc_process[$idx], 9);
            proc_close($this->proc_process[$idx]);
        }

        unset($this->proc_stdin[$idx], $this->proc_stdout[$idx], $this->proc_stderr[$idx], $this->proc_process[$idx], $this->proc_idle['P' . $idx], $pipe_name, $timeout, $data, $idx);
    }

    /**
     * @return void
     */
    public function cleanup(): void
    {
        foreach ($this->proc_status as $idx => $status) {
            if (0 === $this->getStatus($idx)) {
                $this->close($idx);
            }
        }

        unset($idx, $status);
    }

    /**
     * @return void
     */
    public function exit(): void
    {
        foreach ($this->proc_status as $idx => $status) {
            $this->close($idx);
        }

        unset($idx, $status);
    }

    /**
     * @return void
     * @throws \ReflectionException
     */
    public function worker(): void
    {
        $caller = Caller::new();
        $router = Router::new();

        while (true) {
            if (!$this->isStdinReady()) {
                usleep(10000);
                continue;
            }

            $job_line = fgets(STDIN);

            if (false === $job_line) {
                if (feof(STDIN)) {
                    break;
                }

                usleep(10000);
                continue;
            }

            $job_line = trim($job_line);
            $job_data = json_decode($job_line, true);

            try {
                $cmd = $router->parseCgi($job_data['c']);

                if (!is_array($job_data) || !isset($job_data['c']) || [] === $cmd) {
                    throw new \Exception('Process worker data ERROR: ' . $job_line, E_USER_NOTICE);
                }
            } catch (\Throwable $throwable) {
                $this->error->exceptionHandler($throwable, false, false);
                echo $throwable->getMessage() . $this->argv_end_char;

                flush();
                fflush(STDOUT);

                unset($throwable);
                continue;
            }

            $result = [];

            try {
                $result = $caller->runApiFn($cmd, $job_data, false);
            } catch (\Throwable $throwable) {
                $this->error->exceptionHandler($throwable, false, false);
                unset($throwable);
            }

            echo json_encode($result, JSON_FORMAT) . $this->argv_end_char;

            flush();
            fflush(STDOUT);

            unset($job_line, $job_data, $cmd, $result);
        }

        unset($caller, $router);
        exit(0);
    }

    /**
     * @return bool
     */
    public function isStdinReady(): bool
    {
        if ('WINNT' === PHP_OS) {
            return true;
        }

        $read  = [STDIN];
        $write = $except = null;
        $ready = stream_select($read, $write, $except, null);

        unset($read, $write, $except);
        return 1 === $ready;
    }

    /**
     * @return void
     * @throws \ReflectionException
     */
    public function workerStream(): void
    {
        $caller = Caller::new();
        $router = Router::new();

        while (true) {
            $job_json = fgets(STDIN);

            if (false === $job_json) {
                break;
            }

            $job_json = trim($job_json);
            $job_data = json_decode($job_json, true);

            $cmd = $router->parseCgi($job_data['c']);

            if (is_array($job_data) && isset($job_data['c']) && [] !== $cmd) {
                try {
                    $caller->runApiFn($cmd, $job_data, false);
                    flush();
                    fflush(STDOUT);
                } catch (\Throwable $throwable) {
                    $this->error->exceptionHandler($throwable, false, false);
                    unset($throwable);
                }
            }

            unset($job_json, $job_data, $cmd);
        }

        unset($caller, $router);
        exit(0);
    }

    /**
     * @param callable|null ...$stdio_callbacks
     *
     * @return void
     * @throws \ReflectionException
     */
    public function readIPC(callable|null ...$stdio_callbacks): void
    {
        $streams = [];
        $write   = $except = null;

        foreach ($this->proc_stdout as $key => $value) {
            $streams['out_' . $key] = $value;
        }

        foreach ($this->proc_stderr as $key => $value) {
            $streams['err_' . $key] = $value;
        }

        if (0 < stream_select($streams, $write, $except, $this->read_seconds, $this->read_microseconds)) {
            foreach ($streams as $key => $stream) {
                [$type, $idx] = explode('_', $key, 2);

                $idx = (int)$idx;

                while ('' !== ($output = trim(fgets($stream)))) {
                    if ([] === $stdio_callbacks) {
                        $end_marker = $this->proc_end_marker[$idx][count($this->proc_end_marker[$idx]) - 1] ?? '';

                        if ('' === $end_marker || $output === $end_marker) {
                            ++$this->proc_job_done[$idx];
                            $this->proc_job_await[$idx]  = 0;
                            $this->proc_idle['P' . $idx] = $idx;
                            array_pop($this->proc_end_marker[$idx]);
                            $callbacks = array_pop($this->proc_callbacks[$idx]);
                        } else {
                            $callbacks = $this->proc_callbacks[$idx][count($this->proc_callbacks[$idx]) - 1] ?? [null, null];
                        }
                    } else {
                        $callbacks = $stdio_callbacks;
                    }

                    if (is_array($callbacks)) {
                        $this->callFn($output, 'out' === $type ? $callbacks[0] : $callbacks[1]);
                    }
                }
            }
        }

        unset($stdio_callbacks, $write, $except, $streams, $key, $value, $stream, $type, $idx, $output, $end_marker, $callbacks);
    }

    /**
     * @param string        $output
     * @param callable|null $callback
     *
     * @return void
     * @throws \ReflectionException
     */
    protected function callFn(string $output, callable|null $callback): void
    {
        if (is_callable($callback)) {
            try {
                call_user_func($callback, $output);
            } catch (\Throwable $throwable) {
                $this->error->exceptionHandler($throwable, false, false);
                unset($throwable);
            }
        }

        unset($output, $callback);
    }

    /**
     * @param int   $idx
     * @param int   $const_def
     * @param bool  $proc_running
     * @param array $stream_status
     *
     * @return void
     */
    protected function syncProcStatus(int $idx, int $const_def, bool $proc_running, array $stream_status): void
    {
        if ($const_def === ($this->proc_status[$idx] & $const_def)) {
            if ($stream_status['eof'] || (!$proc_running && 0 === $stream_status['unread_bytes'])) {
                $this->proc_status[$idx] &= ~$const_def;
            }
        }

        unset($idx, $const_def, $proc_running, $stream_status);
    }

    /**
     * @return int
     * @throws \ReflectionException
     * @throws \Exception
     */
    protected function getIdleProcIdx(): int
    {
        if ([] === $this->proc_idle) {
            $this->readIPC();

            if ([] === $this->proc_idle) {
                throw new \RuntimeException('No idle proc available');
            }
        }

        $idx    = array_shift($this->proc_idle);
        $status = $this->getStatus($idx);

        if (self::P_STDIN === ($status & self::P_STDIN)) {
            unset($status);
            return $idx;
        }

        if (0 === $status) {
            $this->close($idx);
            $this->run($idx);
        }

        unset($idx, $status);
        return $this->getIdleProcIdx();
    }
}