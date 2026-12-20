<?php
declare(strict_types=1);

final class Readings
{
    // Transport bounds and precision, not clinical alert thresholds.
    const VITALS = [
        'spo2_pct'=>[0,100,2],
        'heart_rate_bpm'=>[0,999,0],
        'systolic_mmhg'=>[0,999,0],
        'diastolic_mmhg'=>[0,999,0],
        'body_temp_c'=>[0,100,2],
    ];
    const AMBIENT = ['ambient_temp_c'=>[-100,150,2],'humidity_pct'=>[0,100,2]];

    public static function timestamp(mixed $value): string
    {
        if (!is_string($value) || !preg_match(
            '/^[1-9]\d{3}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)$/D',
            $value
        )) throw new ApiError('invalid_timestamp',422);
        try {
            $date = new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            throw new ApiError('invalid_timestamp',422);
        }
        $utc = $date->setTimezone(new DateTimeZone('UTC'));
        if (DateTimeImmutable::getLastErrors() || $utc->format('Y') < 1000 || $utc->format('Y') > 9999) {
            throw new ApiError('invalid_timestamp',422);
        }
        return $utc->format('Y-m-d H:i:s.u');
    }

    public static function iso(string $sql): string
    {
        return str_replace(' ','T',$sql).'Z';
    }

    public static function parse(bool $ambient): array
    {
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            throw new ApiError('expected_json',415);
        }
        $raw = file_get_contents('php://input',false,null,0,8193);
        if (strlen($raw)>8192) throw new ApiError('payload_too_large',413);
        try {
            $input = json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiError('invalid_json',400);
        }
        if (!is_array($input) || array_is_list($input)) throw new ApiError('expected_object',422);
        $event = $input['event_id'] ?? null;
        if (!is_string($event) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$event)) {
            throw new ApiError('invalid_event_id',422);
        }
        $row = ['event_id'=>strtolower($event),'measured_at'=>self::timestamp($input['measured_at'] ?? null)];
        if (!$ambient) {
            if (!is_int($input['patient_id'] ?? null) || $input['patient_id']<1) {
                throw new ApiError('invalid_patient_id',422);
            }
            $row['patient_id'] = $input['patient_id'];
            if (isset($input['systolic_mmhg']) !== isset($input['diastolic_mmhg'])) {
                throw new ApiError('incomplete_blood_pressure',422);
            }
        }
        $metrics = $ambient ? self::AMBIENT : self::VITALS;
        if (array_diff_key($input,$row,$metrics)) throw new ApiError('unexpected_field',422);
        if (!array_intersect_key($input,$metrics)) throw new ApiError('missing_metrics',422);
        foreach ($metrics as $key=>[$min,$max,$precision]) {
            if (!array_key_exists($key,$input)) continue;
            $v = $input[$key];
            if ((!is_int($v) && !is_float($v)) || $v<$min || $v>$max || round($v,$precision)!=(float)$v) {
                throw new ApiError("invalid_$key",422);
            }
            $row[$key] = number_format($v,$precision,'.','');
        }
        return $row;
    }
}
