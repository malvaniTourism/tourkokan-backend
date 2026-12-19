<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController;
use App\Services\TimetableExport;

/**
 * The MSRTC timetable for the app to keep on the phone (TK-11).
 * timetableVersion is cheap and asked often; timetable is the full download,
 * asked only when the version the phone holds is out of date.
 */
class TimetableController extends BaseController
{
    public function __construct(private TimetableExport $timetable)
    {
        $this->middleware('auth:api');
    }

    public function version()
    {
        return $this->sendResponse(['version' => $this->timetable->version()], 'Timetable version.');
    }

    public function export()
    {
        return $this->sendResponse($this->timetable->export(), 'Timetable.');
    }
}
