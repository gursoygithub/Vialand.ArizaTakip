<?php

namespace App\Support;

use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\MessageDeserializer;

/**
 * Hands the message over untouched: the personnel handler decodes the JSON
 * itself, so a broken message is set aside instead of stopping the consumer.
 */
class RawKafkaDeserializer implements MessageDeserializer
{
    public function deserialize(ConsumerMessage $message): ConsumerMessage
    {
        return $message;
    }
}
