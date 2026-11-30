<?php

namespace App\Services;

use App\Models\Castrated;
use App\Models\CheckIn;
use App\Models\Food;
use App\Models\Gender;
use App\Models\KindOfPet;
use App\Models\Medicine;
use App\Models\MomentOfDay;
use App\Models\Pet;
use Illuminate\Support\Facades\Log;

/**
 * Service class for handling pet and feeding/medication operations during check-in
 */
class CheckInPetService
{
    /**
     * What goes into `pets.health_conditions`: the "Which?" text, only when the
     * owner answered Yes. It used to store the Yes/No boolean itself ("1"),
     * which threw the details away and showed "⚠️ 1" on /view-check-in.
     */
    public static function healthConditionsFrom(array $health): ?string
    {
        if (! filter_var($health['unusualHealthBehavior'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $details = trim((string) ($health['healthBehaviors'] ?? ''));

        // "Yes" with no details still has to round-trip as Yes (the transformer
        // derives the radio from a non-empty value).
        return $details !== '' ? $details : 'Yes';
    }

    /**
     * Process pet data from check-in form
     *
     * @param  \App\Models\User  $user  The user instance
     * @param  array  $petData  The pet data from the check-in form
     * @return Pet The processed pet instance
     *
     * @throws \Exception If pet data is invalid
     */
    public function processPet($user, array $petData): Pet
    {
        if (! isset($petData['info'])) {
            throw new \Exception('Pet info is required');
        }

        $petInfo = $petData['info'];

        // Validate required fields
        if (empty($petInfo['petBreed']) || empty($petInfo['petColor'])) {
            throw new \Exception('Pet breed and color are required');
        }

        // Get or create related entities
        $gender = Gender::firstOrCreate(['name' => $petInfo['petGender'] ?? 'unknown']);
        $kindOfPet = KindOfPet::firstOrCreate(['name' => $petInfo['petType'] ?? 'unknown']);
        $castrated = Castrated::firstOrCreate(['status' => $petInfo['petSpayed'] ?? 'unknown']);

        // Check if pet exists (by user and basic info)
        $pet = Pet::where('user_id', $user->id)
            ->where('name', $petInfo['petName'])
            ->where('race', $petInfo['petBreed'])
            ->where('color', $petInfo['petColor'])
            ->first();

        $petAttributes = [
            'name' => $petInfo['petName'] ?? null, // Add pet name
            'birth_date' => isset($petInfo['petAge']) ? date('Y-m-d', strtotime($petInfo['petAge'])) : null,
            'race' => $petInfo['petBreed'],
            'color' => $petInfo['petColor'],
            'weight' => $petInfo['petWeight'] ?? null,
            'health_conditions' => self::healthConditionsFrom($petData['health'] ?? []),
            'warnings' => $petData['health']['warnings'] ?? null,
            'gender_id' => $gender->id,
            'kind_of_pet_id' => $kindOfPet->id,
            'castrated_id' => $castrated->id,
        ];

        if ($pet) {
            // Update existing pet
            $pet->update($petAttributes);
        } else {
            // Create new pet
            $petAttributes['user_id'] = $user->id;
            $pet = Pet::create($petAttributes);
        }

        return $pet;
    }

    /**
     * Process pet info for sequential submission
     *
     * Handles both fast check-in (with existing petId) and sequential form submissions (without petId).
     * If petId is provided, updates the existing pet record instead of creating a new one.
     *
     * @param  \App\Models\User  $user  The user instance
     * @param  array  $petInfo  The pet information array
     * @return Pet The created or updated pet instance
     *
     * @throws \Exception If pet data is invalid
     */
    public function processPetInfo($user, array $petInfo): Pet
    {
        // Validate required fields
        if (empty($petInfo['petName']) || empty($petInfo['petType']) || empty($petInfo['petBreed']) || empty($petInfo['petColor'])) {
            throw new \Exception('Pet name, type, breed, and color are required');
        }

        // Get or create related entities
        $gender = Gender::firstOrCreate(['name' => $petInfo['petGender'] ?? 'unknown']);
        $kindOfPet = KindOfPet::firstOrCreate(['name' => $petInfo['petType']]);
        $castrated = Castrated::firstOrCreate(['status' => $petInfo['petSpayed'] ?? 'unknown']);

        $petAttributes = [
            'name' => $petInfo['petName'],
            'birth_date' => isset($petInfo['petAge']) ? date('Y-m-d', strtotime($petInfo['petAge'])) : null,
            'race' => $petInfo['petBreed'],
            'color' => $petInfo['petColor'],
            'weight' => $petInfo['petWeight'] ?? null,
            'gender_id' => $gender->id,
            'kind_of_pet_id' => $kindOfPet->id,
            'castrated_id' => $castrated->id,
            // Health data will be added in step 3
            'health_conditions' => null,
            'warnings' => null,
        ];

        // Check if updating an existing pet (fast check-in with petId)
        if (! empty($petInfo['petId'])) {
            $pet = Pet::where('id', $petInfo['petId'])
                ->where('user_id', $user->id)
                ->first();

            if ($pet) {
                // Update existing pet
                $pet->update($petAttributes);
                Log::info('CheckInPetService: Updated existing pet via fast check-in', [
                    'pet_id' => $pet->id,
                    'user_id' => $user->id,
                ]);

                return $pet;
            } else {
                Log::warning('CheckInPetService: Pet ID provided but pet not found', [
                    'pet_id' => $petInfo['petId'],
                    'user_id' => $user->id,
                ]);
            }
        }

        // A retried submission: when a check-in fails half-way, pressing Submit
        // again replays the whole sequence, and a new check-in's draft carries
        // no pet ids. Without this every replay created a second row for each
        // pet already saved, plus a second open stay for it. Only a pet with an
        // OPEN stay is reused — a returning pet on a new visit still gets a
        // new row, as before.
        $openPet = $this->findPetWithOpenStay($user, $petInfo, $kindOfPet->id);
        if ($openPet) {
            $openPet->update($petAttributes);
            Log::info('CheckInPetService: Reused pet with an open stay (resubmission)', [
                'pet_id' => $openPet->id,
                'user_id' => $user->id,
            ]);

            return $openPet;
        }

        // Create a new pet for sequential submissions or if pet not found
        $petAttributes['user_id'] = $user->id;
        $pet = Pet::create($petAttributes);

        Log::info('CheckInPetService: Created new pet', [
            'pet_id' => $pet->id,
            'user_id' => $user->id,
            'from_fast_checkin' => ! empty($petInfo['petId']),
        ]);

        return $pet;
    }

    /**
     * The owner's pet with the same name, type, breed and colour that is in
     * an open stay right now, if any.
     */
    private function findPetWithOpenStay($user, array $petInfo, int $kindOfPetId): ?Pet
    {
        return Pet::where('user_id', $user->id)
            ->where('name', $petInfo['petName'])
            ->where('kind_of_pet_id', $kindOfPetId)
            ->where('race', $petInfo['petBreed'])
            ->where('color', $petInfo['petColor'])
            ->whereIn('id', CheckIn::open()->where('user_id', $user->id)->select('pet_id'))
            ->orderBy('id')
            ->first();
    }

    /**
     * Process feeding and medication for a pet
     *
     * @param  Pet  $pet  The pet instance
     * @param  CheckIn  $checkIn  The check-in instance
     * @param  array  $petData  The pet data containing feeding and medication info
     */
    public function processFeedingAndMedication(Pet $pet, CheckIn $checkIn, array $petData): void
    {
        Log::info('CheckInPetService: Processing feeding and medication', [
            'pet_id' => $pet->id,
            'checkin_id' => $checkIn->id,
            'feeding_count' => isset($petData['feeding']) ? count($petData['feeding']) : 0,
            'medication_count' => isset($petData['medication']) ? count($petData['medication']) : 0,
        ]);

        // The payload is the pet's full list, not a delta: replace, so re-saving
        // an edited check-in doesn't duplicate every meal and medicine.
        $checkIn->foods()->delete();
        $checkIn->medicines()->delete();

        // Process feeding
        if (isset($petData['feeding']) && is_array($petData['feeding'])) {
            foreach ($petData['feeding'] as $feedData) {
                $momentOfDay = MomentOfDay::firstOrCreate(['name' => $feedData['day_time'] ?? 'morning']);

                Food::create([
                    'name' => $feedData['feeding_med_details'] ?? 'Food',
                    'pet_id' => $pet->id,
                    'moment_of_day_id' => $momentOfDay->id,
                    'check_in_id' => $checkIn->id,
                ]);
            }
            Log::info('CheckInPetService: Created feeding entries', ['count' => count($petData['feeding'])]);
        } else {
            // Create a default food entry if no feeding data provided
            // This ensures the pet_id is properly set even with minimal data
            $momentOfDay = MomentOfDay::firstOrCreate(['name' => 'morning']);
            Food::create([
                'name' => 'Food',
                'pet_id' => $pet->id,
                'moment_of_day_id' => $momentOfDay->id,
                'check_in_id' => $checkIn->id,
            ]);
            Log::info('CheckInPetService: Created default food entry');
        }

        // Process medication
        if (isset($petData['medication']) && is_array($petData['medication'])) {
            foreach ($petData['medication'] as $medData) {
                $momentOfDay = MomentOfDay::firstOrCreate(['name' => $medData['day_time'] ?? 'morning']);

                Medicine::create([
                    'name' => $medData['feeding_med_details'] ?? 'Medicine',
                    'description' => $medData['feeding_med_details'] ?? null,
                    'pet_id' => $pet->id,
                    'moment_of_day_id' => $momentOfDay->id,
                    'check_in_id' => $checkIn->id,
                ]);
            }
            Log::info('CheckInPetService: Created medication entries', ['count' => count($petData['medication'])]);
        } else {
            // Create a default medicine entry if no medication data provided
            // This ensures the pet_id is properly set even with minimal data
            $momentOfDay = MomentOfDay::firstOrCreate(['name' => 'morning']);
            Medicine::create([
                'name' => 'None',
                'description' => '',
                'pet_id' => $pet->id,
                'moment_of_day_id' => $momentOfDay->id,
                'check_in_id' => $checkIn->id,
            ]);
            Log::info('CheckInPetService: Created default medicine entry');
        }
    }
}
