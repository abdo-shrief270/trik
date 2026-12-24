/**
 * The delivery rescues finished by hand on this device since the app was opened: id → what was sent to the courier.
 * The API sends the new day or the address but leaves the rescue in "needs an agent" (it closes when the parcel moves),
 * so without this the row would stay and the same parcel be rescheduled twice.
 */
export const useSettledRescues = () => useState<Record<string, 'rescheduled' | 'address_updated'>>('settled-rescues', () => ({}))
