<?php
chdir(dirname(__FILE__) . '/../');

include_once("./config.php");
include_once("./lib/loader.php");
include_once("./lib/threads.php");

set_time_limit(0);

const RECONNECT_TIME = 60;
// Очередь голосовых фраз (команда text): станция обрывает текущую речь новой командой,
// поэтому следующая фраза уходит только после того, как предыдущая договорена
const TTS_START_WAIT = 4;   // сек ждём начала речи, иначе считаем фразу завершённой
const TTS_MAX_WAIT = 60;    // сек предельное ожидание одной фразы
const TTS_QUEUE_TTL = 120;  // сек жизни фразы в очереди
const TTS_QUEUE_MAX = 20;   // максимум фраз в очереди станции

include_once("./load_settings.php");
include_once(DIR_MODULES . "control_modules/control_modules.class.php");
spl_autoload_register(function ($class_name) {
    $path = DIR_MODULES . 'yadevices/' . $class_name . '.php';
    $path = str_replace('\\', '/', $path);
    @include_once $path;
});

use WSSC\WebSocketClient;
use \WSSC\Components\ClientConfig;

$ctl = new control_modules();

include_once(DIR_MODULES . 'yadevices/yadevices.class.php');
$yadevices_lang = defined('SETTINGS_SITE_LANGUAGE') ? SETTINGS_SITE_LANGUAGE : '';
if ($yadevices_lang && file_exists(ROOT . 'languages/yadevices_' . $yadevices_lang . '.php')) {
    include_once(ROOT . 'languages/yadevices_' . $yadevices_lang . '.php');
}
if (file_exists(ROOT . 'languages/yadevices_default.php')) {
    include_once(ROOT . 'languages/yadevices_default.php');
}
$yadevices = new yadevices();

$latest_check_cycle = 0;
$latest_check = 0;
$sendPlayerState = false;
$volRefresh = '';

echo date("H:i:s") . " " . $yadevices->t('YADEVICES_LOG_START', 'starting') . " " . basename(__FILE__) . PHP_EOL;

//Конфиг
$yadevices->getConfig();
if(!empty($yadevices->config['AUTHORIZED'])){
	//Создаем необходимые ключи для подключения к Quasar и добавляем его в массив Станций
	$quasar['TITLE'] = 'Quasar';
	$quasar['IP'] = 'Quasar';
	$quasar['DEVICE_TOKEN'] = 'Quasar';
	$quasar['IS_CONNECT'] = time();
	$quasar['ANSWER'] = '';
	$stations[] = $quasar;
} else {
	echo date("H:i:s") . " " . $yadevices->t('YADEVICES_LOG_NO_AUTH_CLOUD', 'Authorization is missing! Cloud connection is not being established.') . PHP_EOL;
}

//Сделаем массив с ключамм в виде IOT_ID
$stations_temp = SQLSelect("SELECT * FROM yastations");
foreach($stations_temp as $station){
	$stations[$station['IOT_ID']] = $station;
	//Подключиться нужно сейчас
	$stations[$station['IOT_ID']]['IS_CONNECT'] = time();
	$stations[$station['IOT_ID']]['ANSWER'] = '';
}
unset($stations_temp);
$reloadTime = $yadevices->config['RELOAD_TIME'] ?? 10;

while(true) {
	$stations = connect($stations);
	$ar_read = [];
	$ar_write = [];
	$ar_ex = [];
	foreach($stations as $key => $station){
		if($station['IS_CONNECT'] == 0){
			//Если соединение не ресурс или последнее сообщение было больше 1.5 минут назад, соединение потеряно
			if(is_resource($station['CONNECT']->getSocket()) and $station['LAST_MESSAGE'] > time()-90){
				$ar_read[] = $station['CONNECT']->getSocket();
			} else {
				$stations[$key]['IS_CONNECT'] = time();
				unset($stations[$key]['CONNECT']);
				echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_CONNECTION_LOST_RETRY', 'Connection to %s lost. Attempting to reconnect.'), $station['TITLE']) . PHP_EOL;
			}
		}
	}
	if(!empty($ar_read)){
		try{
			if (($num_changed_streams = stream_select($ar_read, $ar_write, $ar_ex, 0, 200000)) === false) {
				echo date('H:i:s') . ' Error stream_select()' . PHP_EOL;
			}
		} catch (Throwable $e) {
			var_dump($e->getMessage());
		} 
		//нечего читать, просто ждём
	} else {
		sleep(1);
	}
   if(!empty($num_changed_streams)){
		if (!empty($ar_read)) {
			foreach($ar_read as $socket){
				foreach($stations as $key => $station){
					if(isset($station['CONNECT']) and $socket == $station['CONNECT']->getSocket()){
						try{
							$response = $station['CONNECT']->receive();
						} catch(Exception $e){
							$stations[$key]['IS_CONNECT'] = time();
							unset($stations[$key]['CONNECT']);
							echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_CONNECTION_LOST', 'Connection to %s lost.'), $station['TITLE']) . PHP_EOL;
							continue;
						}
						$stations[$key]['LAST_MESSAGE'] = time();
						if($station['TITLE'] == "Quasar"){
							$response = json_decode($response, true);
							if(!isset($response['message'])){
								print_r($response);
								$stations[$key]['IS_CONNECT'] = time();
								unset($stations[$key]['CONNECT']);
								echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_CONNECTION_LOST', 'Connection to %s lost.'), $station['TITLE']) . PHP_EOL;
								continue;
							}
							$message = json_decode($response['message'], true);
							if($response['operation'] == 'update_states')
								$yadevices->receiveQuasar($response);
						} else {
							if($station['CONNECT']->getLastOpcode() == 'ping'){
								try{
									$station['CONNECT']->send($response, 'pong');
								} catch(Exception $e){
									$stations[$key]['IS_CONNECT'] = time();
									unset($stations[$key]['CONNECT']);
									echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_CONNECTION_LOST', 'Connection to %s lost.'), $station['TITLE']) . PHP_EOL;
									continue;
								}
							} else {
								$response_arr = json_decode($response, true);
								//if($station['TITLE'] == "Яндекс Станция") print_r($response_arr);
								if(!isset($response_arr['state'])) {
									echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_UNEXPECTED_MESSAGE', 'Unexpected message from %s: %s'), $station['TITLE'], $response) . PHP_EOL;
									continue;
								}
								if(isset($response_arr['requestId'])){
									if(isset($station['ANSWER'][$response_arr['requestId']])) {
										if($response_arr['status'] != "SUCCESS"){
											echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_COMMAND_ERROR', 'Command execution error %s: %s - %s'), $station['ANSWER'][$response_arr['requestId']]['command'], $station['ANSWER'][$response_arr['requestId']]['value'], $response_arr['status']) . PHP_EOL;
											$yadevices->writeLog(sprintf($yadevices->t('YADEVICES_LOG_COMMAND_RESPONSE_ERROR', 'Error in response to sent command: %s: %s - %s'), $station['ANSWER'][$response_arr['requestId']]['command'], $station['ANSWER'][$response_arr['requestId']]['value'], $response_arr['status']));
										}
										unset($stations[$key]['ANSWER'][$response_arr['requestId']]);
									}
								}
								$state = $response_arr['state'];
								//Очередь фраз: фраза договорена, когда Станция начала говорить и перестала
								if(isset($stations[$key]['TTS_STATE'])){
									$aliceState = (string)($state['aliceState'] ?? '');
									if($aliceState == 'SPEAKING') $stations[$key]['TTS_STATE']['spoke'] = true;
									else if(!empty($stations[$key]['TTS_STATE']['spoke'])) unset($stations[$key]['TTS_STATE']);
								}
								//Если прибавляли громкость, провераяем состояние Станции или убавляем по таймауту
								if(isset($station['TVOLUME'])){
									if((int)$station['TVOLUME']['start'] <= time()){
										if($state['aliceState']=='IDLE'){
											$volRefresh = ['DATANAME'=>$key,'DATAVALUE'=>'setVolume^'.$station['TVOLUME']['volume']];
											unset($stations[$key]['TVOLUME']);
										}
									}
								} else if($station['VOLUME'] != $state['volume'] * 10){
									$stations[$key]['VOLUME'] = $state['volume'] * 10;
									updateData($station, $state['volume'] * 10, 'VOLUME');
								}
								if($station['PLAYING'] != $state['playing']){
									$playing = $state['playing'] == true ? 1 : 0;
									$stations[$key]['PLAYING'] = $playing;
									SQLExec("UPDATE yastations SET PLAYING = '" . $playing . "' WHERE STATION_ID = '" . $station['STATION_ID'] . "'");
									//Отправляем в вебсокет
									postToWebSocket('YADEVICES_STATE_'.$station['ID'], ['playing'=>$state['playing']], 'PostEvent');
								}
								if($state['playing'] or $sendPlayerState){
									if(isset($state['playerState']) and !empty($state['playerState']['title'])){
										$playerState = $state['playerState'];
										if(!empty($playerState['subtitle']) and $station['ARTIST'] != $playerState['subtitle']){
											updateData($station, $playerState['subtitle'], 'ARTIST');
											$stations[$key]['ARTIST'] = $playerState['subtitle'];
										}
										if(!empty($playerState['title']) and $station['TRACK'] != $playerState['title']){
											updateData($station, $playerState['title'], 'TRACK');
											$stations[$key]['TRACK'] = $playerState['title'];
										}
										if(!empty($playerState['extra']['coverURI']) and $station['COVER'] != $playerState['extra']['coverURI']){
											$cover = str_replace('%%', '', $playerState['extra']['coverURI']);
											updateData($station, $cover, 'COVER');
											$stations[$key]['COVER'] = $playerState['extra']['coverURI'];
										}
										//Отправляем в вебсокет
										$cover = $playerState['extra']['coverURI'] ?? '';
										postToWebSocket('YADEVICES_TRACKS_'.$station['ID'], ['on'=>true, 'title'=>$playerState['title'], 'subtitle'=>$playerState['subtitle'], 'cover'=>$cover, 'duration'=>$playerState['duration'], 'progress'=>(int)$playerState['progress'], 'volume'=>round($state['volume']*10, 1), 'playing'=>$state['playing']], 'PostEvent');
									} else {
										postToWebSocket('YADEVICES_TRACKS_'.$station['ID'], ['on'=>false, 'title'=>false, 'subtitle'=>false, 'cover'=>false, 'duration'=>0, 'progress'=>0, 'volume'=>round($state['volume']*10, 1), 'playing'=>$state['playing'], 'online'=>$station['ONLINE'] = 0], 'PostEvent');
									}
									if($sendPlayerState){
										postToWebSocket('YADEVICES_STATE_'.$station['ID'], ['playing'=>$state['playing']], 'PostEvent');
										$sendPlayerState = false;
									}
								}
							}
						}
					}
				}
			}
		}
	}
	//Получаем команды для отправки на Станции
	$operations = checkOperationsQueue('yadevices');
	if(!is_array($operations)) $operations = array();
	if(is_array($volRefresh)){
		$operations[] = $volRefresh;
		$volRefresh = '';
	}
	//Очередь фраз: следующая фраза Станции, если предыдущая договорена или вышло время ожидания
	foreach($stations as $key => $station){
		if(empty($station['TTS_QUEUE'])) continue;
		if(isset($station['TTS_STATE'])){
			$elapsed = microtime(true) - $station['TTS_STATE']['sent'];
			if(empty($station['TTS_STATE']['spoke']) ? $elapsed < TTS_START_WAIT : $elapsed < $station['TTS_STATE']['max']) continue;
			unset($stations[$key]['TTS_STATE']);
		}
		if(!isset($station['CONNECT'])) continue;
		while(!empty($stations[$key]['TTS_QUEUE'])){
			$item = array_shift($stations[$key]['TTS_QUEUE']);
			if($item['time'] < time() - TTS_QUEUE_TTL){
				echo date("H:i:s") . ' ' . sprintf($yadevices->t('YADEVICES_LOG_PHRASE_EXPIRED', 'Phrase for %s expired in queue and was skipped: %s'), $station['TITLE'], $item['value']) . PHP_EOL;
				continue;
			}
			$operations[] = ['DATANAME'=>$key, 'DATAVALUE'=>$item['raw'], 'FROM_TTS_QUEUE'=>1];
			break;
		}
	}
	for ($i=0; $i<count($operations); $i++) {
		$station_id = $operations[$i]["DATANAME"];
		if(!empty($station_id)){
			if(isset($stations[$station_id]['CONNECT'])){
				//Голосовые фразы - через очередь Станции, чтобы не обрывать текущую речь
				$rawCommand = explode('^', (string)$operations[$i]["DATAVALUE"]);
				if($rawCommand[0] == 'text' && empty($operations[$i]['FROM_TTS_QUEUE'])){
					if(!isset($stations[$station_id]['TTS_QUEUE'])) $stations[$station_id]['TTS_QUEUE'] = [];
					if(count($stations[$station_id]['TTS_QUEUE']) >= TTS_QUEUE_MAX) array_shift($stations[$station_id]['TTS_QUEUE']);
					$stations[$station_id]['TTS_QUEUE'][] = ['raw'=>$operations[$i]["DATAVALUE"], 'value'=>$rawCommand[1] ?? '', 'time'=>time()];
					continue;
				}
				if(stripos($operations[$i]["DATAVALUE"], '^')){
					$data = explode('^', $operations[$i]["DATAVALUE"]);
					$command = $data[0];
					$value = $data[1];
					if(isset($data[2])){
						$stations[$station_id]['TVOLUME'] = ['start'=>time()+2, 'end'=>time() + 30, 'volume'=>$stations[$station_id]['VOLUME']*0.1];
						echo date("H:i:s") . ' ' . sprintf($yadevices->t('YADEVICES_LOG_SENDING_SET_VOLUME', 'Sending to %s setVolume: %s'), $stations[$station_id]['TITLE'], $data[2]*0.1) . PHP_EOL;
						$stations[$station_id]['CONNECT']->send($yadevices->message('setVolume', $data[2]*0.1, $stations[$station_id]['DEVICE_TOKEN']));
					}
				} else {
					$command = $operations[$i]["DATAVALUE"];
					$value = '';
				}
				$id = uniqid('');
				$stations[$station_id]['ANSWER'] = [$id=>['command'=>$command,'value'=>$value]];
				if($command == 'playerState') $sendPlayerState = true;
				if(!empty($operations[$i]['FROM_TTS_QUEUE'])){
					$stations[$station_id]['TTS_STATE'] = ['sent'=>microtime(true), 'spoke'=>false,
						'max'=>min(TTS_MAX_WAIT, 5 + 0.12 * mb_strlen((string)$value))];
				}
				$message = $yadevices->message($command, $value, $stations[$station_id]['DEVICE_TOKEN'], $id);
				if($value != '') $value = ': '.$value;
				echo date("H:i:s") . ' ' . sprintf($yadevices->t('YADEVICES_LOG_SENDING_COMMAND_TO', 'Sending to %s %s'), $stations[$station_id]['TITLE'], $command . $value) . PHP_EOL;
				if(!empty($message)) $stations[$station_id]['CONNECT']->send($message);
			}
			else echo date("H:i:s") . ' ' . sprintf($yadevices->t('YADEVICES_LOG_STATION_OFFLINE', 'Station %s is offline. Message not sent.'), $stations[$station_id]['TITLE']) . PHP_EOL;
		}
	}
	
	if ($latest_check_cycle + 15 < time()) {
       $latest_check_cycle = time();
       setGlobal((str_replace('.php', '', basename(__FILE__))) . 'Run', $latest_check_cycle, 1);
    }
	
	if ((time()-$latest_check) > $reloadTime) {
		$latest_check = time();
		   callAPI('/api/module/yadevices', 'GET', array('getonline' => true));
	}
	if (file_exists('./reboot') || isset($_GET['onetime'])) {
		foreach($stations as $station){
			if (isset($station['CONNECT'])) $station['CONNECT']->close();
		}
		exit;
	}
}

function connect($stations){
	global $yadevices;
	//Подключаемся к Станциям, у которых прописан локальный IP и получен токен
	foreach($stations as $key=>$station){
		if($station['IS_CONNECT'] != 0 and $station['IS_CONNECT'] <= time()){
			if(!empty($station['IP']) and !empty($station['DEVICE_TOKEN'])){
				if(!isset($station['CONNECTION_OFF'])){
					echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_CONNECTING', 'Connecting to %s'), $station['TITLE']);
				}
				if($station['TITLE'] == 'Quasar'){
					$url = $yadevices->refreshDevices();
					if(!$url){
						if(!isset($station['CONNECTION_OFF'])){
							echo sprintf($yadevices->t('YADEVICES_LOG_NO_URL', '.....URL not received. Connection attempts every %s seconds.'), RECONNECT_TIME) . PHP_EOL;
							$stations[$key]['CONNECTION_OFF'] = 1;
						}
						$stations[$key]['IS_CONNECT'] = time()+RECONNECT_TIME;
						continue;
					}
					$quazarConfig = new ClientConfig();
					$quazarConfig->setTimeout(1);
					try{
						$connect = new WebSocketClient($url, $quazarConfig);
					} catch(Exception $e) {
						if(!isset($station['CONNECTION_OFF'])){
							echo sprintf($yadevices->t('YADEVICES_LOG_CONNECT_FAILED', '.....Unsuccessful. Connection attempts every %s seconds.'), RECONNECT_TIME) . PHP_EOL;
							$stations[$key]['CONNECTION_OFF'] = 1;
						}
						$stations[$key]['IS_CONNECT'] = time()+RECONNECT_TIME;
						continue;
					}
				} else {
					$glagolConfig = new ClientConfig();
					$glagolConfig->setContextOptions(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
					$glagolConfig->setTimeout(1);
					try{
						$connect = new WebSocketClient('wss://'. $station['IP'].':'.GLAGOL_PORT, $glagolConfig);
					} catch(Exception $e) {
						unset($connect);
						unset($stations[$key]['CONNECT']);
					}
				}
				if(isset($connect)){
					if($station['TITLE'] != 'Quasar'){
						//Обновляем токен
						$token = $yadevices->getDeviceToken($station['STATION_ID'], $station['PLATFORM']);
						if(!$token){
							$stations[$key]['IS_CONNECT'] = time()+RECONNECT_TIME;
							echo date('H:i:s') . sprintf($yadevices->t('YADEVICES_LOG_TOKEN_ERROR', '.....token obtaining error! Disconnecting. Connection attempts every %s seconds.'), RECONNECT_TIME) . PHP_EOL;
							$stations[$key]['CONNECTION_OFF'] = 1;
							$connect->close();
							continue;
						} else {
							$stations[$key]['DEVICE_TOKEN'] = $token;
							updateData($station, 1, 'online');
							$stations[$key]['ONLINE'] = 1;
							$connect->send($yadevices->message('softwareVersion', '', $token));
						}
					}
					$stations[$key]['CONNECT'] = $connect;
					$stations[$key]['LAST_MESSAGE'] = time();
					$stations[$key]['IS_CONNECT'] = 0;
					if(!isset($station['CONNECTION_OFF'])){
						echo $yadevices->t('YADEVICES_LOG_CONNECT_OK_SHORT', '.....Successful!') . PHP_EOL;
					} else {
						echo date('H:i:s') . ' ' . sprintf($yadevices->t('YADEVICES_LOG_CONNECT_OK', 'Connection to %s successful!'), $station['TITLE']) . PHP_EOL;
						unset($stations[$key]['CONNECTION_OFF']);
					}
					//Если есть неотправленное сообщение, например, при устаревании токена (Invalid token)
					if(is_array($station['ANSWER'])){
						foreach($station['ANSWER'] as $id=>$answer){
							$connect->send($yadevices->message($answer['command'], $answer['value'], $token, $id));
							echo date("H:i:s") . ' ' . sprintf($yadevices->t('YADEVICES_LOG_RESENDING', 'Resending to %s %s: %s'), $station['TITLE'], $answer['command'], $answer['value']) . PHP_EOL;
						}
					}
				} else {
					$stations[$key]['IS_CONNECT'] = time()+RECONNECT_TIME;
					if($station['TITLE'] != 'Quasar'){
						updateData($station, 0, 'online');
						$stations[$key]['ONLINE'] = 0;
					}
					if(!isset($station['CONNECTION_OFF'])){
						echo sprintf($yadevices->t('YADEVICES_LOG_CONNECT_FAILED', '.....Unsuccessful. Connection attempts every %s seconds.'), RECONNECT_TIME) . PHP_EOL;
						$stations[$key]['CONNECTION_OFF'] = 1;
					} 
				}
			}
		}
	}
	return $stations;
}

function updateData($station, $value, $prop){
	global $yadevices;
	//if(strlen($value) > 255) $yadevices->writeLog($value);
	if($prop != 'online'){
		SQLExec("UPDATE yastations SET ".$prop." = '" . dbSafe($value) . "' WHERE STATION_ID = '" . $station['STATION_ID'] . "'");
		$params['OLD_VALUE'] = $station[$prop];
		$params['DEVICE_STATE'] = '1';
		$params['ALLOWPARAMS'] = $property['ALLOWPARAMS'] ?? '';
		$params['UPDATED'] = date('Y-m-d H:i:s');
		$params['MODULE'] = 'yadevices';
	}
	$params['NEW_VALUE'] = $value;
	$property = SQLSelectOne("SELECT yadevices_capabilities.* FROM yadevices_capabilities LEFT JOIN yadevices ON yadevices_capabilities.YADEVICE_ID=yadevices.ID WHERE yadevices.IOT_ID LIKE '" . $station['IOT_ID'] . "' AND yadevices_capabilities.TITLE LIKE 'local." .strtolower($prop). "'");
	$yadevices->setProperty($property, $value, $params);
	$property['VALUE'] = $value;
	$property['UPDATED'] = date('Y-m-d H:i:s');
	SQLUpdate('yadevices_capabilities', $property);
}