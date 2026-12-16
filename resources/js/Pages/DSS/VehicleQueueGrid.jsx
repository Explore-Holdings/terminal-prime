import React, { useState } from 'react';
import { CarFront, Phone, Users, X } from 'lucide-react';

const LANGUAGE_COLOR_PALETTES = [
    { bg: 'bg-blue-100', text: 'text-blue-800', border: 'border-blue-300', dot: '#3b82f6', activeBg: 'bg-blue-600 text-white' },
    { bg: 'bg-emerald-100', text: 'text-emerald-800', border: 'border-emerald-300', dot: '#10b981', activeBg: 'bg-emerald-600 text-white' },
    { bg: 'bg-amber-100', text: 'text-amber-800', border: 'border-amber-300', dot: '#f59e0b', activeBg: 'bg-amber-600 text-white' },
    { bg: 'bg-teal-100', text: 'text-teal-800', border: 'border-teal-300', dot: '#14b8a6', activeBg: 'bg-teal-600 text-white' },
    { bg: 'bg-purple-100', text: 'text-purple-800', border: 'border-purple-300', dot: '#a855f7', activeBg: 'bg-purple-600 text-white' },
    { bg: 'bg-rose-100', text: 'text-rose-800', border: 'border-rose-300', dot: '#f43f5e', activeBg: 'bg-rose-600 text-white' },
    { bg: 'bg-indigo-100', text: 'text-indigo-800', border: 'border-indigo-300', dot: '#6366f1', activeBg: 'bg-indigo-600 text-white' },
    { bg: 'bg-cyan-100', text: 'text-cyan-800', border: 'border-cyan-300', dot: '#06b6d4', activeBg: 'bg-cyan-600 text-white' },
    { bg: 'bg-violet-100', text: 'text-violet-800', border: 'border-violet-300', dot: '#8b5cf6', activeBg: 'bg-violet-600 text-white' },
    { bg: 'bg-sky-100', text: 'text-sky-800', border: 'border-sky-300', dot: '#0284c7', activeBg: 'bg-sky-600 text-white' },
    { bg: 'bg-lime-100', text: 'text-lime-800', border: 'border-lime-300', dot: '#84cc16', activeBg: 'bg-lime-600 text-white' },
    { bg: 'bg-pink-100', text: 'text-pink-800', border: 'border-pink-300', dot: '#ec4899', activeBg: 'bg-pink-600 text-white' },
    { bg: 'bg-orange-100', text: 'text-orange-800', border: 'border-orange-300', dot: '#f97316', activeBg: 'bg-orange-600 text-white' },
    { bg: 'bg-fuchsia-100', text: 'text-fuchsia-800', border: 'border-fuchsia-300', dot: '#d946ef', activeBg: 'bg-fuchsia-600 text-white' },
];

const getLanguageStyle = (langName) => {
    if (!langName) return LANGUAGE_COLOR_PALETTES[0];
    const str = String(langName).trim().toLowerCase();
    let hash = 0;
    for (let i = 0; i < str.length; i++) {
        hash = str.charCodeAt(i) + ((hash << 5) - hash);
    }
    const index = Math.abs(hash) % LANGUAGE_COLOR_PALETTES.length;
    return LANGUAGE_COLOR_PALETTES[index];
};

function LanguageBadge({ language, className = '', size = 'md', active = false, count = null }) {
    const style = getLanguageStyle(language);
    const isSmall = size === 'sm';
    
    return (
        <span
            className={`inline-flex items-center gap-1 rounded-full border font-medium transition ${
                isSmall ? 'px-1.5 py-0.2 text-[10px]' : 'px-2.5 py-0.5 text-xs'
            } ${
                active ? style.activeBg + ' border-transparent shadow-sm scale-105 font-bold' : `${style.bg} ${style.text} ${style.border}`
            } ${className}`}
        >
            <span className="w-1.5 h-1.5 rounded-full shrink-0" style={{ backgroundColor: active ? '#ffffff' : style.dot }} />
            <span>{language}</span>
            {count !== null && (
                <span className={`text-[9px] px-1 rounded-full font-bold ml-0.5 ${active ? 'bg-white/30 text-white' : 'bg-black/10 text-current'}`}>
                    {count}
                </span>
            )}
        </span>
    );
}

function ImageBox({ path, className }) {
    if (!path) {
        return (
            <div className={`${className} rounded bg-gray-100 border flex items-center justify-center text-xs text-gray-400`}>
                No Image
            </div>
        );
    }
    return (
        <a href={`/storage/${path}`} target="_blank" rel="noreferrer">
            <img src={`/storage/${path}`} className={`${className} rounded object-cover border`} alt="" />
        </a>
    );
}

function VehicleSlot({ vehicle, number, onClick, selectedLanguageFilter, selectedVehicleTypeFilter, allVehicleTypes = [], isMovedToNextQueue = false, showOnDutyGreenOnly = false }) {
    if (!vehicle) return null;

    const isOnDuty = vehicle.driver?.duty_status === 'on_duty';
    const hasOngoingTrip = vehicle.driver?.trips && vehicle.driver.trips.length > 0;
    const languages = vehicle.driver?.languages || [];
    const languageNames = languages.map(l => l.language_name).filter(Boolean);

    const matchesLang = selectedLanguageFilter ? (languageNames.includes(selectedLanguageFilter) && isOnDuty) : true;
    const matchesType = selectedVehicleTypeFilter ? (vehicle?.vehicle_type === selectedVehicleTypeFilter && isOnDuty) : true;
    
    const isFilterActive = selectedLanguageFilter || selectedVehicleTypeFilter;
    const matchesFilter = matchesLang && matchesType;
    
    const dimClass = isFilterActive && !matchesFilter ? 'opacity-30 grayscale-[50%]' : '';
    
    let highlightRing = '';
    if (isFilterActive && matchesFilter) {
        if (selectedVehicleTypeFilter) {
            const typeIndex = allVehicleTypes.indexOf(vehicle.vehicle_type);
            const ringColors = ['ring-purple-500 bg-purple-50', 'ring-emerald-500 bg-emerald-50', 'ring-orange-500 bg-orange-50', 'ring-pink-500 bg-pink-50', 'ring-cyan-500 bg-cyan-50', 'ring-rose-500 bg-rose-50', 'ring-indigo-500 bg-indigo-50'];
            const ringColor = typeIndex >= 0 ? ringColors[typeIndex % ringColors.length] : 'ring-blue-500 bg-blue-50';
            highlightRing = `ring-2 ${ringColor} ring-offset-1 scale-105 z-10`;
        } else {
            highlightRing = 'ring-2 ring-blue-500 ring-offset-1 scale-105 z-10 bg-blue-50';
        }
    }

    const languageDots = (
        <div className="flex gap-0.5 items-center justify-center absolute bottom-0.5 inset-x-0">
            {languageNames.slice(0, 4).map((lang, idx) => {
                const style = getLanguageStyle(lang);
                return (
                    <span
                        key={idx}
                        className="w-1.5 h-1.5 rounded-full border border-white/80 shadow-xs shrink-0"
                        style={{ backgroundColor: style.dot }}
                        title={lang}
                    />
                );
            })}
            {languageNames.length > 4 && (
                <span className="text-[7px] font-bold text-gray-500 leading-none">+</span>
            )}
        </div>
    );

    if (isMovedToNextQueue) {
        return (
            <div
                className={`w-[38px] h-[38px] rounded-lg flex flex-col items-center justify-start pt-0.5 text-[9px] font-bold border border-gray-300 bg-gray-100 text-gray-400 cursor-not-allowed select-none leading-tight text-center px-0.5 shrink-0 opacity-60 relative ${dimClass} ${highlightRing}`}
                title={`Moved to next queue`}
            >
                <span className="text-[12px] leading-none text-gray-400">{number}</span>
                <span className="text-[8px] font-bold text-gray-500 uppercase tracking-tighter mt-0.5">Moved</span>
            </div>
        );
    }

    const sessionId = vehicle.driver?.session_id ?? null;

    if (hasOngoingTrip && !showOnDutyGreenOnly) {
        return (
            <div
                className={`w-[38px] h-[38px] rounded-lg flex flex-col items-center justify-start pt-0.5 text-[9px] font-bold border border-blue-300 bg-blue-50 text-blue-500 cursor-pointer select-none leading-tight text-center px-0.5 transition hover:bg-blue-100 shrink-0 relative ${dimClass} ${highlightRing}`}
                onClick={() => onClick?.(vehicle)}
                title={`${vehicle.driver?.first_name || ''} (${languageNames.join(', ')})`}
            >
                <span className="text-[12px] leading-none">{number}</span>
                <span className="text-[8px] font-bold text-blue-600 uppercase tracking-tighter mt-0.5">Trip</span>
                {languageDots}
            </div>
        );
    }

    if (!isOnDuty) {
        return (
            <div
                className={`w-[38px] h-[38px] rounded-lg flex flex-col items-center justify-start pt-0.5 text-[9px] font-bold border border-red-300 bg-red-50 text-red-400 cursor-pointer select-none leading-tight text-center px-0.5 transition hover:bg-red-100 shrink-0 relative ${dimClass} ${highlightRing}`}
                onClick={() => onClick?.(vehicle)}
                title={`${vehicle.driver?.first_name || ''} (${languageNames.join(', ')})`}
            >
                <span className="text-[12px] leading-none">{number}</span>
                <span className="text-[8px] font-semibold text-red-500 uppercase mt-0.5">Off</span>
                {languageDots}
            </div>
        );
    }

    return (
        <div
            className={`w-[38px] h-[38px] rounded-lg flex flex-col items-center justify-start pt-1 text-[16px] font-bold border border-green-400 bg-green-50 text-green-700 cursor-pointer select-none leading-tight text-center px-0.5 transition hover:bg-green-100 hover:shadow-md hover:scale-110 shrink-0 relative ${dimClass} ${highlightRing}`}
            onClick={() => onClick?.(vehicle)}
            title={`${vehicle.driver?.first_name || ''} (${languageNames.join(', ')})`}
        >
            <span className="leading-none">{number}</span>
            {languageDots}
        </div>
    );
}

const getVehicleSlotNumber = (vehicle) => {
    const registration = vehicle?.driver?.registration_number ?? vehicle?.registration_number ?? '';
    const match = registration.match(/\d+/);
    return match ? parseInt(match[0], 10) : null;
};

export default function VehicleQueueGrid({ vehicles = [] }) {
    const [selectedVehicle, setSelectedVehicle] = useState(null);
    const onDutyVehicles = [...vehicles]
        .filter(vehicle => vehicle.driver?.duty_status === 'on_duty')
        .sort((a, b) => new Date(a.driver?.checked_in_at || 0) - new Date(b.driver?.checked_in_at || 0));

    return (
        <section className="bg-white shadow p-5 mb-6 overflow-visible w-full border-2 border-slate-700 sticky top-6">
            <div className="flex items-center gap-2 mb-4">
                <CarFront className="text-green-700" size={22} />
                <h2 className="text-lg font-bold text-gray-800">Vehicles Checked In</h2>
            </div>
            <div className="flex flex-wrap gap-4 items-start">
                {onDutyVehicles.length ? (
                    <div className="flex-1 min-w-[260px] max-h-[420px] overflow-y-auto rounded-lg border border-gray-200 bg-white p-3">
                        <div className="flex flex-wrap gap-1.5">
                            {onDutyVehicles.map(vehicle => {
                                const slotNumber = getVehicleSlotNumber(vehicle) ?? '-';
                                return (
                                    <VehicleSlot
                                        key={vehicle.id}
                                        vehicle={vehicle}
                                        number={slotNumber}
                                        showOnDutyGreenOnly
                                        onClick={() => setSelectedVehicle({ ...vehicle, _slotNumber: slotNumber })}
                                    />
                                );
                            })}
                        </div>
                    </div>
                ) : (
                    <p className="text-sm text-gray-500 py-4">No on-duty drivers are checked in.</p>
                )}
                <div className="w-full sm:w-[280px] shrink-0 border border-gray-200 rounded-xl bg-gray-50 flex flex-col shadow-sm min-h-[180px] overflow-hidden">
                    {selectedVehicle ? (
                        <div className="relative h-[200px] w-full bg-gray-200 shrink-0 rounded-t-xl overflow-hidden">
                            <button
                                type="button"
                                onClick={() => setSelectedVehicle(null)}
                                className="absolute top-2 right-2 z-20 rounded-full bg-black/60 p-1.5 text-white hover:bg-black/80 transition"
                                aria-label="Remove driver card"
                                title="Remove driver card"
                            ><X size={14} /></button>
                            <div className="absolute top-2 left-2 bg-blue-700 text-white text-[11px] font-black px-2.5 py-0.5 rounded-full z-10 shadow-lg border border-blue-500">
                                Slot {selectedVehicle._slotNumber ?? '-'}
                            </div>
                            <div className="absolute top-10 right-2 flex flex-wrap gap-1 z-10 justify-end max-w-[150px]">
                                {selectedVehicle.driver?.languages?.map(language => (
                                    <LanguageBadge key={language.id || language.language_name} language={language.language_name} size="sm" />
                                ))}
                            </div>
                            <ImageBox path={selectedVehicle.pictures?.front_view ?? selectedVehicle.front_view} className="w-full h-full object-cover" />
                            <div className="absolute inset-0 bg-gradient-to-t from-black/90 via-black/40 to-transparent pointer-events-none" />
                            <div className="absolute bottom-2 left-2 right-2 flex items-end justify-between gap-2 pointer-events-none">
                                <div className="text-white pl-1 drop-shadow-md flex-1 min-w-0">
                                    <p className="text-[14px] font-bold leading-tight truncate">{selectedVehicle.driver?.first_name ?? 'Driver'} {selectedVehicle.driver?.last_name ?? ''}</p>
                                    <p className="text-[11px] text-gray-200 font-medium mt-0.5 truncate">{selectedVehicle.driver?.mobile_number ?? '-'}</p>
                                    <p className="text-[11px] text-yellow-300 font-bold tracking-wide mt-0.5 truncate">{selectedVehicle.registration_number ?? '-'}</p>
                                </div>
                                <div className="bg-white/10 backdrop-blur-md border border-white/20 rounded-lg p-1.5 text-white shadow-sm shrink-0 min-w-[110px]">
                                    <div className="grid grid-cols-2 gap-x-2 gap-y-1 text-[9px]">
                                        <div className="font-bold truncate">{selectedVehicle.vehicle_type ?? '-'}</div>
                                        <div className="font-bold truncate">{selectedVehicle.brand ?? '-'} {selectedVehicle.model ?? ''}</div>
                                        <div className="col-span-2 border-t border-white/20 pt-1 mt-0.5 flex justify-between items-center">
                                            <span>Passengers: <strong>{selectedVehicle.seating_capacity ?? '-'}</strong></span>
                                            <span>Luggage: <strong>{selectedVehicle.luggage_capacity ?? '-'}</strong></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    ) : (
                        <div className="flex flex-1 items-center justify-center p-6 text-center text-gray-400">
                            <p className="text-xs font-medium">Click a number to view driver details</p>
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}
