<?php

/*
 * Personnel source. "mssql": the old _TGRY_PERSONEL view, read every five
 * minutes (employee:sync). "kafka": GYS.HR's personnel feed
 * (hr.personnel.changed.v1), consumed continuously by hr:consume-personnel.
 */
return [

    'source' => env('HR_SOURCE', 'mssql'),

    'kafka' => [
        'brokers' => env('HR_KAFKA_BROKERS'),
        'topic' => env('HR_KAFKA_TOPIC', 'gys.hr.dev.personnel.v1'),
        'group_id' => env('HR_KAFKA_GROUP_ID', 'gys.ticket.personnel'),
        'security_protocol' => env('HR_KAFKA_SECURITY_PROTOCOL', 'SASL_SSL'),
        'sasl_mechanism' => env('HR_KAFKA_SASL_MECHANISM', 'PLAIN'),
        'username' => env('HR_KAFKA_USERNAME'),
        'password' => env('HR_KAFKA_PASSWORD'),
        'ca_location' => env('HR_KAFKA_CA_LOCATION'),

        // Whether the broker certificate must name the host we connect to.
        // Off only when the certificate lacks the broker's IP/name (dev).
        'verify_hostname' => (bool) env('HR_KAFKA_VERIFY_HOSTNAME', true),

        // Field of the message's data holding the TC kimlik no (GYS adds it
        // for the mobile app). Empty: no TC is read.
        'tc_field' => env('HR_KAFKA_TC_FIELD'),

        // Only messages of this tenant are processed (tenant isolation).
        'tenant_id' => env('HR_KAFKA_TENANT_ID'),

        // Work calendar per person (hr.work-calendar.changed.v1), read every
        // five minutes for people's own working hours. Empty: not read.
        'work_calendar_topic' => env('HR_KAFKA_WORK_CALENDAR_TOPIC'),
        'work_calendar_group_id' => env('HR_KAFKA_WORK_CALENDAR_GROUP_ID', 'gys-ticket-dev.work-calendar'),

        // Organization units (hr.organization-node.changed.v1). Empty: not read.
        'events_topic' => env('HR_KAFKA_EVENTS_TOPIC'),

        // True stops reading the feed (the personnel list stays as it is).
        // For a second site sharing the group with production: Kafka gives
        // each message to only one of them.
        'paused' => (bool) env('HR_KAFKA_PAUSED', false),

        // Handled event ids are kept this long to drop repeated messages.
        'inbox_days' => (int) env('HR_KAFKA_INBOX_DAYS', 30),
    ],

];
