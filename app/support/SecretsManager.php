<?php

namespace App\Support;

use Aws\Exception\AwsException;
use Aws\SecretsManager\SecretsManagerClient;

class SecretsManager
{
    public static function load(): void
    {
        $configPath = base_path('config.runtime.json');

        // Local/dev environment
        // If config file doesn't exist, skip AWS loading
        if (!file_exists($configPath)) {
            return;
        }

        $config = json_decode(file_get_contents($configPath), true);

        if (!$config) {
            throw new \RuntimeException('Invalid runtime config JSON.');
        }

        $driver = $config['secrets_driver'] ?? 'env';

        if ($driver !== 'aws') {
            return;
        }

        $region = $config['aws_region'] ?? null;
        $secretName = $config['aws_secret_name'] ?? null;

        if (!$region || !$secretName) {
            throw new \RuntimeException('AWS config missing.');
        }

        try {
            $client = new SecretsManagerClient([
                'version' => 'latest',
                'region' => $region,
            ]);

            $result = $client->getSecretValue([
                'SecretId' => $secretName,
            ]);

            $secretString = $result['SecretString'] ?? null;

            if (!$secretString) {
                throw new \RuntimeException('AWS secret empty.');
            }

            $secrets = json_decode($secretString, true);

            if (!is_array($secrets)) {
                throw new \RuntimeException('AWS secret JSON invalid.');
            }

            foreach ($secrets as $key => $value) {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv("$key=$value");
            }

        } catch (AwsException $e) {
            throw new \RuntimeException(
                'AWS Secrets Manager error: ' . $e->getMessage()
            );
        }
    }
}
