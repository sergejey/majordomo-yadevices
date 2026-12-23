<?php

if ($this->mode == 'switch') {
    $iot_id = gr('iot_id');
    if (gr('value') == 1) $value = 0;
    else $value = 1;
    $sendCMD = $this->sendValueToYandex($iot_id, 'devices.capabilities.on_off', $value);
    usleep(500000);
    $this->redirect("?view_mode=" . $this->view_mode);
}

//Добавим иконки из БД
include_once "utils/devices_url.php";

$qry = "1";

$title = gr('title');
if ($title) {
    $qry .= " AND (TITLE LIKE '%" . DBSafe($title) . "%' OR IOT_ID='" . DBSafe($title) . "')";
    $out['TITLE'] = htmlspecialchars($title);
    $out['FILTER_SET'] = 1;
}

$linked = gr('linked', 'int');
if ($linked) {
    $linked_devices = SQLSelect("SELECT DISTINCT(YADEVICE_ID) FROM yadevices_capabilities WHERE LINKED_OBJECT!=''");
    if (isset($linked_devices[0])) {
        $linked_devices = array_map('current', $linked_devices);
        $linked_devices[] = 0;
        $qry .= " AND ID IN(" . implode($linked_devices, ',') . ")";
    }
    $out['FILTER_SET'] = 1;
    $out['LINKED'] = $linked;
}

$device_type = gr('device_type');
if ($device_type) {
    $out["DEVICE_TYPE"] = $device_type;
    $qry .= " AND DEVICE_TYPE='" . DBSafe($device_type) . "'";
    $out['FILTER_SET'] = 1;
}
$out['TYPES'] = SQLSelect("SELECT DISTINCT(DEVICE_TYPE) AS TITLE FROM yadevices ORDER BY DEVICE_TYPE");

$house = gr('house');
if ($house) {
    $out["HOUSE"] = $house;
    $qry .= " AND HOUSE='" . DBSafe($house) . "'";
    $out['FILTER_SET'] = 1;
}
$out['HOUSES'] = SQLSelect("SELECT DISTINCT(HOUSE) AS TITLE FROM yadevices ORDER BY HOUSE");

$room = gr('room');
if ($room) {
    $out["ROOM"] = $room;
    if ($room == '---') {
        $qry .= " AND ROOM=''";
    } else {
        $qry .= " AND ROOM='" . DBSafe($room) . "'";
    }
    $out['FILTER_SET'] = 1;
}
$out['ROOMS'] = SQLSelect("SELECT DISTINCT(ROOM) AS TITLE FROM yadevices ORDER BY ROOM");
$total = count($out['ROOMS']);
for ($i = 0; $i < $total; $i++) {
    if ($out['ROOMS'][$i]['TITLE'] == '') {
        $out['ROOMS'][$i]['TITLE'] = '---';
    }
}

$devices = SQLSelect("SELECT * FROM yadevices WHERE $qry ORDER BY TITLE");
$out['TOTAL_FOUND'] = count($devices);

$linked_devices = array();
$properties_temp = SQLSelect("SELECT * FROM yadevices_capabilities");
foreach ($properties_temp as $prop) {
    if (($prop['TITLE'] == 'devices.capabilities.on_off' or $prop['TITLE'] == 'local.online') and $prop['VALUE'] == 1) {
        $properties[$prop['YADEVICE_ID']] = $prop['VALUE'];
    }
    if ($prop['LINKED_OBJECT'] != '') {
        $linked_devices[$prop['YADEVICE_ID']][] = "'" . $prop['LINKED_OBJECT'] . "'";
    }
}
unset($properties_temp);
foreach ($devices as $key => $device) {
    $on = '';
    if (isset($properties[$device['ID']])) {
        $devices[$key]["VALUE"] = 0;
        if ($properties[$device['ID']] == 1) {
            $on = '_on';
            $devices[$key]["VALUE"] = 1;
        }
    }
    if (isset($linked_devices[$device['ID']])) {
        $s_devices = SQLSelect("SELECT * FROM devices WHERE LINKED_OBJECT IN (" . implode(',', $linked_devices[$device['ID']]) . ")");
        $devices[$key]['DEVICES'] = $s_devices;
    }
    if (stripos($device['DEVICE_TYPE'], 'devices.types.station') !== false) unset($devices[$key]["VALUE"]);
    $devices[$key]["ICON"] = $devices_URL[$device['DEVICE_TYPE'] . $on] ?? 'https://yastatic.net/s3/pudya/app/_/cf97acc6d0252b23.webp';
}
if ($devices[0]['ID']) {
    $out['RESULT'] = $devices;
}
