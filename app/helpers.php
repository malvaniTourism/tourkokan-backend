<?php

use Illuminate\Support\Facades\DB;
use App\Models\City;
use App\Models\User;
use App\Models\Place;
use App\Models\Photos;
use App\Models\Product;
use App\Models\Blog;
use App\Models\Food;
use App\Models\Site;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Geocoder\Geocoder;
use Illuminate\Support\Facades\Mail;

function currentDate()
{
    $date = date('YmdHis');
    return $date;
}

function getDbColumns($tableName)
{
    return DB::getSchemaBuilder()->getColumnListing($tableName);
}

function getData($id, $model)
{
    $data = null;

    switch ($model) {
        case 'City':
            $data = City::find($id);
            break;

        case 'User':
            $data = User::find($id);
            break;

        case 'Place':
            $data = Place::find($id);
            break;

        case 'Photos':
            $data = Photos::find($id);
            break;

        case 'Blog':
            $data = Blog::find($id);
            break;

        case 'Food':
            $data = Food::find($id);
            break;

        case 'Site':
            $data = Site::find($id);
            break;

        case 'Product':
            // Only live listings. This resolver backs the public favourite / rating /
            // comment endpoints, so a draft or rejected product must not be reachable
            // through them. See docs/VENDOR_PRODUCTS_DESIGN.md §7.
            $data = Product::live()->find($id);
            break;

        default:
            # code...
            break;
    }

    return $data;
}

function getModels($path)
{
    $out = [];
    $results = scandir($path);
    foreach ($results as $result) {
        if ($result === '.' or $result === '..') continue;
        $filename = $path . '/' . $result;
        logger($filename);
        if (is_dir($filename)) {
            $out = array_merge($out, getModels($filename));
        } else {
            $out[] = substr($filename, 0, -4);
        }
    }
    return $out;
}



function isValidReturn($value, $key = null, $ret = null)
{
    if ($key == null) {
        if (is_array($value) && !isset($value[$key]))
            return $ret;
        else if (is_array($value) && isset($value[$key]))
            return $value[$key];
        else
            return (($value === 'null' || $value === null || trim($value) == '') ? $ret : trim($value));
    }
    return ((!isset($value[$key])
        || $value[$key] === null
        || (!is_array($value[$key]) && strtolower($value[$key]) === 'null')
        || (!is_array($value[$key]) && trim($value[$key]) == ''))
        ? $ret
        : ((!is_array($value[$key]) && is_string($value[$key]))
            ? trim($value[$key])
            : $value[$key]));
}

function uploadFile($file, $destination)
{
    $filename = uniqid() . '.' . $file->getClientOriginalExtension();
    $path     = $destination . '/' . $filename;

    Storage::put($path, file_get_contents($file));

    return ['path' => $path]; // Store storage path only — use storageUrl() to get full URL
}

/**
 * Convert a stored file path to a full URL.
 * Handles both legacy full URLs (http/https) and new storage paths gracefully.
 */
function storageUrl(?string $path): ?string
{
    if (empty($path)) {
        return null;
    }
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        return $path; // Legacy full URL — return as-is
    }
    return Storage::url($path);
}

function callExternalAPI($method, $url, $payload)
{
    // Validate HTTP method
    $validMethods = ['get', 'post', 'put', 'delete', 'patch'];
    if (!in_array(strtolower($method), $validMethods)) {
        Log::error("Invalid HTTP method: $method");
        return null;
    }

    try {
        // Make the HTTP request
        $response = Http::timeout(10)->{$method}($url, $payload);

        // Check if the response status is 200 OK
        if ($response->status() === 200) {
            $data = $response->json();

            // Check if the status in the response data is 'OK'
            if (isValidReturn($data, 'status') == "OK") {
                return $data;
            } else {
                Log::error("API responded with an error: " . json_encode($data));
            }
        } else {
            Log::error("HTTP request failed: " . $response->status() . " " . $response->body());
        }
    } catch (\Exception $e) {
        Log::error("Exception occurred while calling external API: " . $e->getMessage());
    }

    return null;
}

/**
 * The fixed point the app's onboarding stored instead of reading the phone's
 * GPS, from April 2026 until it was fixed: 17.985222, 48.6658998, on the
 * Yemen–Saudi border. Every install that onboarded in that window still holds
 * it and sends it at sign-in. It is never a real traveller's location, so it
 * is never geocoded or saved.
 */
function isPlaceholderLocation($latitude, $longitude): bool
{
    return is_numeric($latitude) && is_numeric($longitude)
        && abs((float) $latitude - 17.985222) < 0.001
        && abs((float) $longitude - 48.6658998) < 0.001;
}

/**
 * The address to store for a pair of coordinates — or null when there is
 * nothing worth storing.
 *
 * Every place that saves a traveller's location goes through this rather than
 * getLocationDetails() directly, because reverse geocoding is optional and the
 * location is not. getLocationDetails() asks Google to turn the point into a
 * district and a PIN; when that fails — no key configured, a key without the
 * Geocoding API, Google down — it returns an error code, and every caller used
 * to drop the location silently. Production ran without a key, so no account
 * ever got a location and every profile map said "No location set yet". The
 * map needs only the coordinates, so those are now kept on their own when the
 * lookup fails, and the descriptive fields can be filled in later.
 *
 * Refused outright: anything that is not a real coordinate pair (junk, out of
 * range, 0,0 — what an unset GPS reading looks like) and the old onboarding
 * placeholder. With no key configured Google is not called at all: a request
 * that cannot succeed only makes the sign-in that triggered it slower.
 *
 * Stored to two decimal places, about a kilometre. A phone's fix is good to a
 * metre or so, which is a traveller's exact doorstep — personal data the
 * profile map has no use for. The lookup uses the rounded point too, or
 * Google's street-level formatted address would be stored beside it and undo
 * the rounding. The placeholder check runs on the exact values first, since
 * rounding moves them outside its tolerance.
 */
function addressFromCoordinates($latitude, $longitude): ?array
{
    if (! is_numeric($latitude) || ! is_numeric($longitude)) {
        return null;
    }

    $lat = (float) $latitude;
    $lng = (float) $longitude;

    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
        return null;
    }

    if (isPlaceholderLocation($lat, $lng)) {
        return null;
    }

    $rounded = [
        'latitude'  => sprintf('%.2f', round($lat, 2)),
        'longitude' => sprintf('%.2f', round($lng, 2)),
    ];

    if (filled(config('geocoder.key'))) {
        $details = getLocationDetails($rounded['latitude'], $rounded['longitude']);

        if (is_array($details)) {
            // getLocationDetails() echoes back what it was given; restate the
            // rounded pair so no future change there can store more precision.
            return array_merge($details, $rounded);
        }

        Log::warning('Reverse geocoding failed; saving coordinates only', [
            'result' => is_scalar($details) ? $details : gettype($details),
        ]);
    }

    return $rounded;
}

function getLocationDetails($latitude, $longitude)
{
    if (empty($latitude) || empty($longitude)) {
        return null;
    }

    // Checked here, the one place every save goes through — sign-up, Google
    // sign-in and the profile update all geocode before they store anything.
    if (isPlaceholderLocation($latitude, $longitude)) {
        return null;
    }

    // Each rounded point (about a kilometre) is asked of Google once in 25
    // days at most (its terms allow keeping a result 30), and never past the
    // free calls a month: then only the coordinates are saved.
    $cacheKey = 'geocode:' . sprintf('%.2f,%.2f', (float) $latitude, (float) $longitude);
    if (is_array($cached = \Illuminate\Support\Facades\Cache::get($cacheKey))) {
        return $cached;
    }
    if (! \App\Services\Geo\GoogleQuota::take('geocoding_essentials')) {
        return null;
    }

    try {

        $country = null;
        $state = null;
        $block = null;
        $district = null;
        $city = null;
        $place = null;
        $pincode = null;

        // Bounded: this runs inside sign-up and sign-in, and an unbounded call
        // to Google would hold the whole request open for as long as it hangs.
        $client = new \GuzzleHttp\Client(['timeout' => 5, 'connect_timeout' => 3]);

        $geocoder = new Geocoder($client);

        $geocoder->setLanguage('en');

        $geocoder->setApiKey(config('geocoder.key'));

        $location =  $geocoder->getAddressForCoordinates($latitude, $longitude);

        if ($location) {
            $place = $location['formatted_address'];

            foreach ($location['address_components'] as $component) {
                $types = $component->types;
                if (in_array('country', $types) && in_array('political', $types)) {
                    $country = $component->long_name;
                } elseif (in_array('administrative_area_level_1', $types) && in_array('political', $types)) {
                    $state = $component->long_name;
                } elseif (in_array('administrative_area_level_2', $types) && in_array('political', $types)) {
                    $block = $component->long_name;
                } elseif (in_array('administrative_area_level_3', $types) && in_array('political', $types)) {
                    $district = $component->long_name;
                } elseif (in_array('locality', $types) && in_array('political', $types)) {
                    $city = $component->long_name;
                } elseif (in_array('postal_code', $types)) {
                    $pincode = $component->long_name;
                }
            }

            $site = Site::select('id', 'name', 'mr_name', 'parent_id')->where('name', $city)->first();

            $address = array(
                'country' => $country,
                'state' => $state,
                'block' => $block,
                'district' => $district,
                'place' => $place,
                'site_id' => isValidReturn($site, 'id'),
                'pincode' => $pincode,
                'latitude' => $latitude,
                'longitude' => $longitude
            );

            \Illuminate\Support\Facades\Cache::put($cacheKey, $address, now()->addDays(25));

            return $address;
        }
    } catch (ClientException $e) {
        $response = $e->getResponse();
        $statusCode = $response->getStatusCode();
        // $reasonPhrase = $response->getReasonPhrase();
        return  $statusCode;
    } catch (\Exception $e) {
        return  $e->getMessage();
    }
}


function sendOTP($otp, $destination, $user, $use = 'login')
{
    $otpMessage = '';
    $subject = 'Tourkokan OTP'; // Default subject

    if ($use === 'login') {
        $otpMessage = 'Your One-Time Password (OTP) for logging into Tourkokan is:';
    } elseif ($use === 'account_delete') {
        $otpMessage = 'Your One-Time Password (OTP) to delete your account on Tourkokan is:';
        $subject = 'Tourkokan Account Deletion OTP'; // You can also change the subject accordingly
    }

    $data = [
        'subject' => $subject,
        'content' => '
        <html>
        <head>
            <style>
                body {
                    font-family: Arial, sans-serif;
                    line-height: 1.6;
                    margin: 0;
                    padding: 0;
                }
                .container {
                    max-width: 600px;
                    margin: auto;
                    padding: 20px;
                    border: 1px solid #ccc;
                    border-radius: 5px;
                }
                h2 {
                    color: #333;
                }
                p {
                    margin-bottom: 15px;
                }
                .otp {
                    font-size: 24px;
                    font-weight: bold;
                    color: #007bff;
                }
                .signature {
                    margin-top: 20px;
                    color: #666;
                }
            </style>
        </head>
        <body>
            <div class="container">
                <h2> Tourkokan </h2>
                <p>Hello,</p>
                <p>' . $otpMessage . ' <span class="otp">' . $otp . '</span></p>
                <p>Please use this OTP to complete your process. If you did not request this OTP, please ignore this message.</p>
                <p>Thank you,</p>
                <p class="signature">Team Tourkokan</p>
            </div>
        </body>
        </html>
    ',
    ];

    switch ($destination) {
        case 'email':
            $data['email'] = $user->email;

            Mail::send('email-template', $data, function ($message) use ($data) {
                $message->to($data['email'])
                    ->subject($data['subject'])
                    ->from('no-reply@tourkokan.com', 'Tourkokan');
            });
            break;

        case 'mobile':
            return 'not yet implemented';
            break;

        default:
            return 'Invalid choice';
            break;
    }

    return 1;
}
