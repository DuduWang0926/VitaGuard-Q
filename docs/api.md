# VitaGuard_Q · M3 接口约定

开发地址 http://localhost:8080/api/v1。HTTP 仅用于本机虚构数据，跨网络部署应启用 HTTPS。所有时间使用带时区的 ISO 8601 字符串，精度最高微秒，返回 UTC。以下 ID 为示例。

## 设备写入

请求头使用 `Content-Type: application/json` 和 `Authorization: Bearer <64位设备密钥>`。服务端根据密钥识别设备。设备 UUID 用于管理，不能代替密钥。每次只提交一个事件，最多 8192 字节。

### POST /measurements

```json
{
  "event_id": "b8140df5-298d-4692-b802-4c5ff459ac85",
  "patient_id": 101,
  "measured_at": "2026-12-20T14:32:08+08:00",
  "spo2_pct": 98,
  "heart_rate_bpm": 76,
  "systolic_mmhg": 120,
  "diastolic_mmhg": 78,
  "body_temp_c": 36.6
}
```

patient_id 是「医疗档案」中的数字编号。每次都检查当前设备绑定关系。至少一项指标，血压必须成对。缺测项省略，不能传 null、字符串或用零填充。ECG 预留，当前不接收。

### POST /environment

```json
{
  "event_id": "dec4fc62-57f6-4cc9-b7ed-2f7677fe507f",
  "measured_at": "2026-12-20T14:33:00+08:00",
  "ambient_temp_c": 23.4,
  "humidity_pct": 54
}
```

环境温湿度至少提供一项。禁止传入 patient_id。两类上报都禁止传入 device_id、received_at 或未知字段。

| 指标 | 接口输入范围 | 精度 |
| --- | --- | --- |
| 血氧、相对湿度 | 0–100 % | 两位小数 |
| 心率 | 0–999 bpm | 整数 |
| 收缩压、舒张压 | 0–999 mmHg | 整数 |
| 体温 | 0–100 °C | 两位小数 |
| 环境温度 | -100–150 °C | 两位小数 |

这些是开发阶段的数据格式限制，不用于健康判断。实机联调时依传感器规格复核。

### 响应和重试

首次写入返回 201 及 `{"id":1,"event_id":"...","duplicate":false}`。每台设备、每类接口分别按 event_id 去重。相同测量重试必须复用 UUID、时间、档案编号和数值，返回 200、原编号和 duplicate=true。并发重试由事务、设备行锁和唯一索引保护。按 measured_at 排序，received_at 仅记录入库时间。设备时钟应自行校准。

| 状态 | 含义 |
| --- | --- |
| 400 / 413 / 415 | JSON 无法解析、请求过大或内容类型错误 |
| 401 | 未提供有效密钥或设备已删除 |
| 403 | 设备未绑定档案、已解绑或档案已归档 |
| 409 | 相同事件编号对应不同内容 |
| 422 | 缺字段、非法类型、精度、范围或时间错误 |
| 429 | 每设备每自然分钟最多 120 次，错误密钥每来源 IP 每分钟最多 60 次。按 Retry-After 等待 |

### 会话查询

用浏览器登录后访问以下 GET 地址。生理数据要求拥有档案权限，环境数据要求独立的设备查看权限。管理员可查询所有有效对象。无会话返回 401，无对应权限或对象已归档返回 404。设备密钥无读取权限。

- /patients/101/measurements
- /patients/101/latest
- /devices/1/environment
- /devices/1/latest

历史接口支持 from（含）、to（不含）、metric（按字段名筛选有该值的记录）、limit（默认 50，最多 200）、before（上一页返回的 next_before）。时区加号在 URL 内编码为 %2B。示例 `/patients/101/measurements?metric=heart_rate_bpm&limit=10`。响应含 items 和 next_before，末页游标为 null。

最新值响应 latest 按字段分别取最新非空数值，包含 value、id、device_id 和 measured_at。没有测量时对应字段为 null。相同测量时间以较大记录编号优先。
