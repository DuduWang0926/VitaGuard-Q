UPDATE devices SET device_uid=UUID() WHERE device_uid IS NULL;
