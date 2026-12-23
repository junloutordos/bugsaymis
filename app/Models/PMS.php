<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PMS extends Model
{
    use HasFactory;

    protected $table = 'ict_pms';

    protected $fillable = [
        'title',
        'school_year',
        'school_year_id',
        'office_area',
        'room_id',
        'frequency',
        'status',
        'performed_by',
        'remarks',
        'created_by',
        'approval_status',
        'approved_by',
        'approved_at',
        'declined_reason',
    ];

    // Remove pms_date here because multiple dates will live in ict_pms_dates

    protected $casts = [
        // no need for pms_date cast anymore
    ];

    /**
     * Many-to-Many: PMS ↔ ICT Equipments
     */
    public function equipments()
    {
        return $this->allEquipments()->wherePivotNull('removed_at');
    }

    /** Every equipment ever placed on this schedule, including the removed ones. */
    public function allEquipments()
    {
        return $this->belongsToMany(
            ICTEquipment::class,
            'ict_pms_equipment',
            'ict_pms_id',
            'equipment_id'
        )->withPivot('removed_at', 'removed_by', 'removal_reason', 'removal_remarks')->withTimestamps();
    }

    /**
     * Performed by a user (technician, IT staff, etc.)
     */
    public function performedBy()
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    /**
     * The user who originally created this schedule (Prepared By).
     */
    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The OCD-role user who approved this schedule (Noted By).
     */
    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * One PMS has many schedule dates
     */
    public function dates()
    {
        return $this->hasMany(PMSDate::class, 'ict_pms_id');
    }

    /**
     * The Room (Data Management) this schedule's Office/Area refers to.
     */
    public function room()
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * The Faculty Loading school year this schedule was created under.
     */
    public function schoolYear()
    {
        return $this->belongsTo(\App\Models\FacultyLoading\SchoolYear::class);
    }
}
