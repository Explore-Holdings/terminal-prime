<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Trip;
use App\Models\Country;
use App\Models\Vehicle;
use App\Models\RateSetting;
use App\Models\LocationVehiclePrice;
use App\Models\DriverLanguage;
use App\Models\UserLoginLog;
use App\Models\TripFinance;
use App\Models\Expense;
use App\Models\Payout;
use App\Models\Finance;
use App\Models\Customer;
use App\Models\CustomerSurvey;
use App\Models\User;
use App\Models\Driver;
use App\Models\ServiceCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CounterController extends Controller
{
    public function dssIndex(Request $request)
    {
        $filter = $request->query('filter', 'today');
        
        if ($filter === 'this_week') {
            $startDate = now()->startOfWeek();
        } elseif ($filter === 'this_month') {
            $startDate = now()->startOfMonth();
        } elseif ($filter === 'this_year') {
            $startDate = now()->startOfYear();
        } elseif ($filter === 'all_time') {
            $startDate = now()->subYears(50);
        } else {
            $startDate = now()->startOfDay();
        }

        // 1. Shift & Cash
        $currentShiftLog = UserLoginLog::where('user_id', Auth::id())
            ->whereNull('logout_at')
            ->latest('login_at')
            ->first();

        $totalCashCollected = 0;
        $handedOverCash = 0;
        $cashInHand = 0;
        $shiftTrips = collect();

        if ($currentShiftLog) {
            $shiftTrips = TripFinance::with(['trip.customer', 'driver', 'agentUser'])
                ->whereHas('trip', function ($q) use ($currentShiftLog) {
                    $q->where('trip_assigned_by', Auth::id())
                      ->where('trip_assigned_at', '>=', $currentShiftLog->login_at);
                })
                ->latest()
                ->get();
            
            $totalCashCollected = $shiftTrips->sum('total_amount');
            $handedOverCash = $shiftTrips->sum('received_amount');
            $cashInHand = $totalCashCollected - $handedOverCash;
        }

        $staffOnShift = UserLoginLog::whereNull('logout_at')->distinct('user_id')->count('user_id');

        // 2. Trips & Fleet
        $activeTripsCount = Trip::where('status', '!=', 'Completed')->count();
        $completedTodayCount = Trip::where('status', 'Completed')->where('trip_ended_at', '>=', $startDate)->count();
        $availableDriversCount = Driver::where('driver_status', 'Active')
            ->where('duty_status', 'on_duty')
            ->whereDoesntHave('trips', function ($q) {
                $q->where('status', '!=', 'Completed');
            })->count();
        $offDutyDriversCount = Driver::where('duty_status', 'off_duty')->count();
        $suspendedDriversCount = Driver::where('driver_status', 'Suspended')->count();
        $suspendedDriversList = Driver::where('driver_status', 'Suspended')->get();

        // 3. Finance & Accounting
        $totalRevenueToday = TripFinance::where('created_at', '>=', $startDate)->sum('total_amount');
        $pendingPayouts = TripFinance::sum('balance');
        $totalExpensesToday = Expense::where('expense_date', '>=', $startDate)->sum('amount');
        $netProfit = $totalRevenueToday - $totalExpensesToday; 
        
        $recentFinancialTransactions = TripFinance::with(['trip.customer', 'driver'])
            ->latest()
            ->limit(10)
            ->get();

        // 4. Customers, Surveys & Users
        $totalCustomers = Customer::count();
        $newTodayCustomers = Customer::where('created_at', '>=', $startDate)->count();
        $surveysCollected = CustomerSurvey::count();
        $avgSatisfaction = CustomerSurvey::avg('journey_rating') ?? 0;
        $activeSystemUsers = User::count();

        $vehicles = Vehicle::with([
                'driver.languages',
                'driver.serviceCategories' => function ($q) {
                    $q->whereNotIn('service_categories.id', [4, 8, 9, 10]);
                },
                'pictures',
                'driver.trips' => function ($q) {
                    $q->where('status', '!=', 'Completed');
                }
            ])
            ->select('vehicles.*')
            ->join('drivers', 'drivers.id', '=', 'vehicles.driver_id')
            ->where('drivers.driver_status', 'Active')
            ->orderByRaw("
                CASE
                    WHEN drivers.duty_status = 'on_duty' THEN 0
                    ELSE 1
                END
            ")
            ->orderByRaw("COALESCE(drivers.session_id, 0) ASC")
            ->orderBy('drivers.checked_in_at', 'asc')
            ->get();

        $ongoingTrips = Trip::with(['driver.vehicle', 'customer', 'agent.user', 'shortTripBy'])
            ->where('status', '!=', 'Completed')
            ->latest()
            ->get();

        return Inertia::render('DSS/Index', [
            'metrics' => [
                'totalCashCollected' => $totalCashCollected,
                'handedOverCash' => $handedOverCash,
                'cashInHand' => $cashInHand,
                'staffOnShift' => $staffOnShift,
                'shiftTrips' => $shiftTrips,

                'activeTripsCount' => $activeTripsCount,
                'completedTodayCount' => $completedTodayCount,
                'availableDriversCount' => $availableDriversCount,
                'offDutyDriversCount' => $offDutyDriversCount,
                'suspendedDriversCount' => $suspendedDriversCount,
                'suspendedDriversList' => $suspendedDriversList,

                'totalRevenueToday' => $totalRevenueToday,
                'pendingPayouts' => $pendingPayouts,
                'totalExpensesToday' => $totalExpensesToday,
                'netProfit' => $netProfit,
                'recentFinancialTransactions' => $recentFinancialTransactions,

                'totalCustomers' => $totalCustomers,
                'newTodayCustomers' => $newTodayCustomers,
                'surveysCollected' => $surveysCollected,
                'avgSatisfaction' => round((float)$avgSatisfaction, 1),
                'activeSystemUsers' => $activeSystemUsers,
                'onlineNow' => $staffOnShift,
            ],
            'vehicles' => $vehicles,
            'ongoingTrips' => $ongoingTrips,
            'filter' => $filter,
            'lastReorderedAt' => Cache::get('counter_last_reordered_at'),
        ]);
    }

    public function index()
    {
        // Auto-release stale locks older than 5 minutes
        Agent::where('status', 'Pending')
            ->whereNotNull('processing_by')
            ->where('processing_at', '<', now()->subMinutes(5))
            ->update([
                'processing_by' => null,
                'processing_at' => null,
            ]);

        return Inertia::render('Counter/Index', [
            'pendingAgents' => Agent::with(['user:id,name', 'processor:id,name', 'customers'])
                ->where('status', 'Pending')
                ->latest()
                ->get(),

            'ongoingTrips' => $this->getOngoingTripsQuery()->get(),

            'vehicles' => $this->getVehiclesQueueQuery()->get(),
                
            'queueVersion' => $this->computeQueueVersion(),
            'createdCustomerId' => session('created_customer_id'),
            'createdAgentId' => session('created_agent_id'),
            'invoicePath' => session('invoice_path'),
            'countries' => Country::select('id', 'country_name')->orderBy('country_name')->get(),
            'rateSetting' => RateSetting::where('is_active', true)->latest()->first(),
            'locationVehiclePrices' => LocationVehiclePrice::orderBy('city')->get(),
            'vehicleRates' => DB::table('vehicle_rates')->get(),
            'dbLanguages' => DriverLanguage::select('language_name')
                ->distinct()
                ->whereNotNull('language_name')
                ->where('language_name', '!=', '')
                ->orderBy('language_name')
                ->pluck('language_name'),

            'myTrips' => Trip::with([
                    'driver' => function ($q) {
                        $q->select('id', 'first_name', 'last_name', 'mobile_number');
                    },
                    'driver.vehicle:id,driver_id,registration_number',
                    'customer',
                    'tripFinance'
                ])
                ->where('trip_assigned_by', Auth::id())
                ->where('status', '!=', 'Cancelled')
                ->latest('trip_assigned_at')
                ->take(50)
                ->get(),

            'shortTrips' => \App\Models\ShortTrip::with(['trip.customer', 'driver.vehicle', 'assignedBy', 'checkedInBy'])
                ->latest('assigned_at')
                ->take(50)
                ->get(),

            'serviceCategories' => ServiceCategory::whereNotIn('id', [4, 8, 9, 10])->get(),
            'lastReorderedAt' => Cache::get('counter_last_reordered_at'),
            'pettyCash' => DB::table('petty_cash')->sum('amount'),
            'agentUsers' => User::with('role:id,name')
                ->whereHas('role', function ($rq) {
                    $rq->whereIn(DB::raw('LOWER(TRIM(roles.name))'), ['agent', 'counter staff', 'staff', 'manager']);
                })
                ->whereDoesntHave('role', function ($rq) {
                    $rq->whereIn(DB::raw('LOWER(TRIM(roles.name))'), ['driver', 'admin']);
                })
                ->orderBy('name')
                ->get(['id', 'name', 'agent_id', 'role_id', 'designation']),
            'counterSellingRates' => DB::table('counter_selling_rate')
                ->select('id', 'city_name', 'sedan', 'suv', 'van', 'luxury_sedan')
                ->orderBy('city_name')
                ->get(),
            'rentACarRates' => DB::table('rent_a_car_rates')
                ->select('id', 'vehicle_category', 'rate')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function checkout(Request $request)
    {
        $userId = Auth::id();
        if (!$userId) {
            return redirect()->route('login');
        }

        $log = UserLoginLog::where('user_id', $userId)
            ->whereNull('logout_at')
            ->latest('login_at')
            ->first();

        if ($log) {
            $shiftId = 'SHIFT-' . str_pad($log->id, 2, '0', STR_PAD_LEFT);
            $log->update([
                'logout_at' => now(),
                'shift_id' => $shiftId,
            ]);
            $logId = $log->id;
        } else {
            $newLog = UserLoginLog::create([
                'user_id' => $userId,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'login_at' => now()->subHours(1),
                'logout_at' => now(),
            ]);
            $shiftId = 'SHIFT-' . str_pad($newLog->id, 2, '0', STR_PAD_LEFT);
            $newLog->update(['shift_id' => $shiftId]);
            $logId = $newLog->id;
        }

        Cache::forget('counter_last_reordered_at');

        $currentPettyCash = \Illuminate\Support\Facades\DB::table('petty_cash')->where('id', 1)->value('amount') ?? 100000;
        
        \App\Models\PettyCashShiftLog::create([
            'shift_id' => $shiftId,
            'ending_balance' => $currentPettyCash,
            'amount_spent' => 100000.00 - $currentPettyCash,
        ]);

        \App\Models\PettyCashRequest::create([
            'shift_id' => $shiftId,
            'balance_amount' => $currentPettyCash,
            'needed_amount' => 100000.00 - $currentPettyCash,
            'status' => 'Pending',
            'requested_by' => $userId,
        ]);

        // Removed automatic update so Finance has to approve it
        // \Illuminate\Support\Facades\DB::table('petty_cash')->update(['amount' => 100000.00]);

        return redirect()->route('counter.checkout-summary', $logId);
    }

    public function reorderSession(Request $request)
    {
        $request->validate([
            'driver_ids' => 'required|array',
            'driver_ids.*' => 'integer|exists:drivers,id',
            'target_session' => 'required|integer|min:1',
        ]);

        // Include drivers on active trips as well (per user request)
        \App\Models\Driver::whereIn('id', $request->driver_ids)
            ->update(['session_id' => $request->target_session]);

        Cache::forever('counter_last_reordered_at', now()->toIso8601String());

        return back()->with('success', 'Session reordered successfully.');
    }

    public function lockCustomer(Request $request)
    {
        $request->validate(['agent_id' => 'required|integer']);

        $agent = Agent::find($request->agent_id);
        if ($agent) {
            $agent->update([
                'processing_by' => auth()->id(),
                'processing_at' => now(),
            ]);
        }

        return response()->json(['success' => true]);
    }

    public function newBooking(Request $request)
    {
        $user = Auth::user();
        $bookingNumber = 'CB-' . date('ymd') . '-' . strtoupper(Str::random(4));

        $agent = Agent::create([
            'user_id' => $user->id,
            'name' => 'Walk-in Customer',
            'status' => 'Pending',
            'booking_type' => 'Transfer',
            'currency' => 'LKR',
            'price' => 0,
            'passenger_count' => 1,
            'luggage_count' => 0,
            'booking_number' => $bookingNumber,
            'processing_by' => $user->id,
            'processing_at' => now(),
        ]);

        return response()->json([
            'agent' => $agent->load(['user', 'customers']),
        ]);
    }

    public function unlockCustomer(Request $request)
    {
        $agentId = $request->input('agent_id');
        if ($agentId) {
            $agent = Agent::find($agentId);
            if ($agent) {
                if ($agent->customers()->count() === 0 && str_starts_with($agent->booking_number ?? '', 'CB-') && $agent->status === 'Pending') {
                    $agent->forceDelete();
                } else {
                    $agent->update([
                        'processing_by' => null,
                        'processing_at' => null,
                    ]);
                }
            }
        } else {
            Agent::where('processing_by', auth()->id())->update([
                'processing_by' => null,
                'processing_at' => null,
            ]);
        }

        return response()->json(['success' => true]);
    }

    public function checkoutSummary(UserLoginLog $userLoginLog)
    {
        $user = $userLoginLog->user;

        [$trips, $rentACarBookings, $paymentSummary] = $this->checkoutData($userLoginLog);

        return Inertia::render('Counter/CheckoutSummary', [
            'log' => $userLoginLog,
            'user' => $user,
            'trips' => $trips,
            'paymentSummary' => $paymentSummary,
            'rentACarBookings' => $rentACarBookings,
        ]);
    }

    public function handover(UserLoginLog $userLoginLog)
    {
        $userLoginLog->update([
            'handed_over_at' => now(),
        ]);

        return back()->with('success', 'Handover to manager registered successfully.');
    }

    public function downloadPdf(UserLoginLog $userLoginLog)
    {
        $user = $userLoginLog->user;

        [$trips, $rentACarBookings, $paymentSummary] = $this->checkoutData($userLoginLog);

        $pettyCashReturns = [];
        if ($userLoginLog->shift_id) {
            $pettyCashReturns = \App\Models\PettyCashReturn::with('customer')
                ->where('shift_id', $userLoginLog->shift_id)
                ->latest()
                ->get();
        }

        $pdf = Pdf::loadView('pdf.checkout-summary', [
            'log' => $userLoginLog,
            'user' => $user,
            'trips' => $trips,
            'paymentSummary' => $paymentSummary,
            'rentACarBookings' => $rentACarBookings,
            'pettyCashReturns' => $pettyCashReturns,
        ]);
        $pdf->getDomPDF()->set_option('isPhpEnabled', true);

        return $pdf->download('checkout-summary-' . $userLoginLog->id . '.pdf');
    }

    private function checkoutData(UserLoginLog $log): array
    {
        $shiftId = $log->shift_id ?: 'SHIFT-' . str_pad($log->id, 2, '0', STR_PAD_LEFT);
        $trips = Trip::with(['customer.agent', 'agent', 'driver.vehicle', 'tripFinance'])
            ->where(function ($query) use ($log, $shiftId) {
                $query->where('shift_id', $shiftId)
                    ->orWhere(function ($legacy) use ($log) {
                        $legacy->whereNull('shift_id')
                            ->where('trip_assigned_by', $log->user_id)
                            ->whereBetween('trip_assigned_at', [$log->login_at, $log->logout_at ?? now()]);
                    });
            })
            ->latest()->get()
            ->filter(fn ($trip) => $trip->shift_id === $shiftId)->values();

        // Rentals are paid without assigning a driver/trip. Older payments have
        // no shift stamp, so resolve their last payment editor and timestamp.
        $rentACarBookings = Customer::with('agent')
            ->whereHas('agent', fn ($query) => $query->where('booking_type', 'Rent a Car'))
            ->where(function ($query) use ($log, $shiftId) {
                $query->where('payment_shift_id', $shiftId)
                    ->orWhere(function ($legacy) use ($log) {
                        $legacy->whereNull('payment_shift_id')->whereNull('paid_at')
                            ->where('paid_amount', '>', 0)
                            ->whereBetween('updated_at', [$log->login_at, $log->logout_at ?? now()])
                            ->whereHas('agent', fn ($agent) => $agent->where('currency_updated_by', $log->user_id));
                    });
            })->latest()->get()
            ->filter(function ($customer) use ($shiftId, $log) {
                if ($customer->payment_shift_id) return $customer->payment_shift_id === $shiftId;
                $paymentLog = UserLoginLog::where('user_id', $log->user_id)
                    ->where('login_at', '<=', $customer->updated_at)
                    ->where(fn ($q) => $q->whereNull('logout_at')->orWhere('logout_at', '>=', $customer->updated_at))
                    ->latest('login_at')->latest('id')->first();
                return $paymentLog && $paymentLog->id === $log->id;
            })->values();

        $customers = Customer::with('agent')->where('payment_shift_id', $shiftId)->get()
            ->concat($trips->pluck('customer')->filter(fn ($customer) => $customer && !$customer->payment_shift_id))
            ->concat($rentACarBookings)->unique('id')->values();

        $paymentSummary = $this->buildPaymentSummary($trips, $customers);
        foreach ($trips as $trip) {
            if ($trip->customer?->payment_shift_id && $trip->customer->payment_shift_id !== $shiftId) {
                $customer = clone $trip->customer;
                $customer->payment_notes = [];
                $customer->payment_method = 'Payment recorded in another shift';
                $customer->transaction_id = null;
                $customer->card_number = null;
                $customer->paid_amount = 0;
                $trip->setRelation('customer', $customer);
            }
        }

        return [$trips, $rentACarBookings, $paymentSummary];
    }

    private function buildPaymentSummary($trips, $customers)
    {
        $byMethod = [];
        $currencies = [];
        $cashNotesMap = [];
        $posTransactions = [];

        foreach ($customers as $customer) {

            $paymentNotes = $customer->payment_notes;
            if (is_string($paymentNotes)) {
                $paymentNotes = json_decode($paymentNotes, true);
            }

            if (!is_array($paymentNotes) || empty($paymentNotes)) {
                $paymentNotes = $customer->payment_method ? [[
                    'method' => $customer->payment_method,
                    'amount' => $customer->paid_amount ?? 0,
                    'currency' => $customer->agent?->new_currency ?? $customer->agent?->currency ?? 'LKR',
                    'transaction_id' => $customer->transaction_id,
                    'card_number' => $customer->card_number,
                ]] : [];
            }

            foreach ($paymentNotes as $p) {
                $method = $p['method'] ?? 'Other';
                $currency = strtoupper($p['currency'] ?? 'LKR');
                $amount = (float)($p['amount'] ?? 0);

                if (!isset($byMethod[$method])) {
                    $byMethod[$method] = [
                        'total' => 0,
                        'currencies' => [],
                        'count' => 0,
                    ];
                }
                $byMethod[$method]['total'] += $amount;
                $byMethod[$method]['count'] += 1;
                $byMethod[$method]['currencies'][$currency] = ($byMethod[$method]['currencies'][$currency] ?? 0) + $amount;

                $currencies[$currency] = ($currencies[$currency] ?? 0) + $amount;

                if (str_contains(strtoupper($method), 'POS')) {
                    $posTransactions[] = [
                        'customer_name' => $customer->name,
                        'customer_code' => $customer->customer_code,
                        'method' => $method,
                        'amount' => $amount,
                        'currency' => $currency,
                        'transaction_id' => $p['transaction_id'] ?? $customer->transaction_id,
                        'card_number' => $p['card_number'] ?? $customer->card_number,
                    ];
                }

                if ($method === 'Cash' && !empty($p['notes']) && is_array($p['notes'])) {
                    foreach ($p['notes'] as $note) {
                        $noteVal = (float)($note['amount'] ?? 0);
                        $noteQty = (int)($note['count'] ?? 0);
                        $noteCur = strtoupper($note['currency'] ?? $currency);

                        if ($noteVal > 0 && $noteQty > 0) {
                            $key = $noteCur . '_' . $noteVal;
                            if (!isset($cashNotesMap[$key])) {
                                $cashNotesMap[$key] = [
                                    'currency' => $noteCur,
                                    'note_value' => $noteVal,
                                    'count' => 0,
                                    'total' => 0,
                                ];
                            }
                            $cashNotesMap[$key]['count'] += $noteQty;
                            $cashNotesMap[$key]['total'] += ($noteVal * $noteQty);
                        }
                    }
                }
            }
        }

        $cashNotes = array_values($cashNotesMap);
        usort($cashNotes, function ($a, $b) {
            if ($a['currency'] === $b['currency']) {
                return $b['note_value'] <=> $a['note_value'];
            }
            return strcmp($a['currency'], $b['currency']);
        });

        return [
            'byMethod' => $byMethod,
            'currencies' => $currencies,
            'cashNotes' => $cashNotes,
            'posTransactions' => $posTransactions,
            'totals' => [
                'trips_count' => count($trips),
                'total_amount' => $trips->sum(fn($t) => $t->tripFinance?->total_amount ?? 0),
                'driver_share' => $trips->sum(fn($t) => $t->tripFinance?->driver_share ?? 0),
                'agent_share' => $trips->sum(fn($t) => $t->tripFinance?->agent_share ?? 0),
                'balance' => $trips->sum(fn($t) => $t->tripFinance?->balance ?? 0),
            ],
        ];
    }

    public function converter(Request $request)
    {
        return Inertia::render('Counter/Converter', [
            'initialCurrency' => $request->query('currency', 'USD'),
            'initialAmount' => $request->query('amount', 0),
        ]);
    }

    private function computeQueueVersion(): string
    {
        // Timestamp maxima can stay unchanged when multiple queue updates happen
        // within the same DB timestamp precision. Fingerprint the fields that
        // determine queue membership and ordering instead.
        $driverState = Driver::query()
            ->select(['id', 'driver_status', 'duty_status', 'checked_in_at', 'session_id'])
            ->orderBy('id')
            ->get()
            ->toJson();
        $tripState = Trip::query()
            ->where('status', '!=', 'Completed')
            ->select(['id', 'driver_id', 'status', 'updated_at'])
            ->orderBy('id')
            ->get()
            ->toJson();
        $cacheVer = Cache::get('counter_last_reordered_at', 0);
        return md5("{$driverState}_{$tripState}_{$cacheVer}");
    }

    public function getQueueVersion()
    {
        return response()->json([
            'version' => $this->computeQueueVersion(),
        ]);
    }

    protected function getVehiclesQueueQuery()
    {
        return Vehicle::with([
                'driver' => function ($q) {
                    $q->select([
                        'id', 'registration_number', 'first_name', 'last_name', 'full_name',
                        'mobile_number', 'driver_photo', 'driver_status',
                        'duty_status', 'checked_in_at', 'session_id'
                    ]);
                },
                'driver.languages',
                'driver.serviceCategories' => function ($q) {
                    $q->whereNotIn('service_categories.id', [4, 8, 9, 10]);
                },
                'pictures' => function ($q) {
                    $q->select('id', 'vehicle_id', 'front_view');
                },
                'driver.trips' => function ($q) {
                    $q->select('id', 'driver_id', 'status')->where('status', '!=', 'Completed');
                }
            ])
            ->select([
                'vehicles.id', 'vehicles.driver_id', 'vehicles.registration_number',
                'vehicles.vehicle_type', 'vehicles.brand', 'vehicles.model',
                'vehicles.vehicle_year', 'vehicles.color', 'vehicles.seating_capacity',
                'vehicles.luggage_capacity'
            ])
            ->join('drivers', 'drivers.id', '=', 'vehicles.driver_id')
            ->where('drivers.driver_status', 'Active')
            ->orderByRaw("
                CASE
                    WHEN drivers.duty_status = 'on_duty' THEN 0
                    ELSE 1
                END
            ")
            ->orderByRaw("COALESCE(drivers.session_id, 0) ASC")
            ->orderBy('drivers.checked_in_at', 'asc');
    }

    protected function getOngoingTripsQuery()
    {
        return Trip::with([
                'driver' => function ($q) {
                    $q->select('id', 'first_name', 'last_name', 'mobile_number');
                },
                'customer',
                'agent.user:id,name',
                'driver.vehicle:id,driver_id,registration_number'
            ])
            ->where('status', '!=', 'Completed')
            ->latest();
    }

    public function getVehiclesQueue()
    {
        return response()->json([
            'vehicles' => $this->getVehiclesQueueQuery()->get(),
            'ongoingTrips' => $this->getOngoingTripsQuery()->get(),
            'lastReorderedAt' => Cache::get('counter_last_reordered_at'),
            'version' => $this->computeQueueVersion(),
        ]);
    }

    /**
     * Look up vehicle via FMS API (configured in .env FMS_API_URL) and get category rate.
     */
    public function lookupFmsVehicle(Request $request)
    {
        $regNo = trim($request->query('reg_no', ''));
        $clean = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $regNo));

        if (strlen($clean) < 3) {
            return response()->json([
                'success' => false,
                'found' => false,
                'message' => 'Vehicle registration number is too short.',
            ]);
        }

        $fmsUrl = rtrim((string) (config('services.fms.url') ?? env('FMS_API_URL')), '/');
        $syncSecret = (string) (config('services.fms.secret') ?? env('FMS_SYNC_SECRET'));

        $vehData = null;

        // 1. Call FMS API endpoint
        try {
            $apiRes = Http::withToken($syncSecret)
                ->withOptions([
                    'curl' => [
                        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                        CURLOPT_TCP_NODELAY => 1,
                    ],
                ])
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-SYNC-SECRET' => $syncSecret,
                ])
                ->timeout(4)
                ->get("{$fmsUrl}/vehicles/by-reg-no", [
                    'reg_no' => $regNo,
                ]);

            if ($apiRes->successful()) {
                $vehData = $apiRes->json();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('FMS API lookup request error: ' . $e->getMessage());
        }

        // Fallback: Query local FMS database (fmd.vehicles) directly if API did not return vehicle
        if (empty($vehData) || !empty($vehData['error']) || (empty($vehData['reg_no']) && empty($vehData['id']))) {
            try {
                $dbVeh = DB::table('fmd.vehicles')
                    ->leftJoin('fmd.vehicle_categories', 'fmd.vehicles.vehicle_category_id', '=', 'fmd.vehicle_categories.id')
                    ->leftJoin('fmd.companies', 'fmd.vehicles.company_id', '=', 'fmd.companies.id')
                    ->select(
                        'fmd.vehicles.*',
                        'fmd.vehicle_categories.name as category_name',
                        'fmd.companies.name as company_name'
                    )
                    ->whereRaw('UPPER(REPLACE(REPLACE(fmd.vehicles.reg_no, " ", ""), "-", "")) = ?', [$clean])
                    ->orWhereRaw('UPPER(REPLACE(REPLACE(fmd.vehicles.reg_no, " ", ""), "-", "")) LIKE ?', ['%' . $clean . '%'])
                    ->first();

                if ($dbVeh) {
                    $vehData = [
                        'id' => $dbVeh->id,
                        'reg_no' => $dbVeh->reg_no,
                        'make' => $dbVeh->make ?? '',
                        'model' => $dbVeh->model ?? '',
                        'color' => $dbVeh->color ?? '',
                        'year' => $dbVeh->year_of_manufacture ?? $dbVeh->year ?? '',
                        'status' => $dbVeh->status ?? 'active',
                        'category' => $dbVeh->category_name ?? $dbVeh->category ?? '',
                        'company_id' => $dbVeh->company_id ?? 1,
                        'company_name' => $dbVeh->company_name ?? 'FMS Fleet',
                    ];
                }
            } catch (\Throwable $dbEx) {
                \Illuminate\Support\Facades\Log::warning('FMS DB vehicle lookup notice: ' . $dbEx->getMessage());
            }
        }

        // 2. If vehicle data found (via API or DB)
        if (!empty($vehData) && empty($vehData['error']) && (!empty($vehData['reg_no']) || !empty($vehData['id']))) {
            $categoryName = trim($vehData['category'] ?? $vehData['category_name'] ?? $vehData['vehicle_type'] ?? '');

            // Lookup matching rate in rent_a_car_rates
            $rateRecord = null;
            if ($categoryName) {
                $rateRecord = DB::table('rent_a_car_rates')
                    ->whereRaw('LOWER(TRIM(vehicle_category)) = ?', [strtolower($categoryName)])
                    ->orWhere('vehicle_category', 'LIKE', '%' . $categoryName . '%')
                    ->first();
            }

            $dailyRate = $rateRecord ? (float)$rateRecord->rate : null;

            return response()->json([
                'success' => true,
                'found' => true,
                'source' => !empty($dbVeh) ? 'FMS Database' : 'FMS API',
                'vehicle' => [
                    'id' => $vehData['id'] ?? null,
                    'reg_no' => $vehData['reg_no'] ?? $regNo,
                    'make' => $vehData['make'] ?? '',
                    'model' => $vehData['model'] ?? '',
                    'color' => $vehData['color'] ?? '',
                    'year' => $vehData['year'] ?? '',
                    'status' => $vehData['status'] ?? 'active',
                    'category' => $categoryName,
                    'company_id' => $vehData['company_id'] ?? null,
                    'company_name' => $vehData['company_name'] ?? null,
                ],
                'rate' => $dailyRate,
                'rate_record' => $rateRecord,
            ]);
        }

        return response()->json([
            'success' => true,
            'found' => false,
            'message' => 'Vehicle not found in FMS.',
        ]);
    }
}
