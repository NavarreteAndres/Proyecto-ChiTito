<?php
return ['device'=>'device01','stale_seconds'=>15,'operator_hash'=>env('CHITITO_OPERATOR_HASH'),'mqtt'=>['host'=>env('MQTT_HOST'),'port'=>(int)env('MQTT_PORT',8883),'username'=>env('MQTT_USERNAME'),'password'=>env('MQTT_PASSWORD'),'publisher'=>env('MQTT_PUBLISHER'),'publisher_password'=>env('MQTT_PUBLISHER_PASSWORD'),'ca'=>env('MQTT_CA','/run/mqtt/ca.crt')]];
