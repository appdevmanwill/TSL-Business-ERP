/** A form date belongs to the selected company, independent of the device timezone. */
export function companyToday(timeZone?: string | null, at: Date = new Date()): string {
  const partsFor = (zone: string) => new Intl.DateTimeFormat('en-CA', {
    timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(at);
  let parts: Intl.DateTimeFormatPart[];
  try {
    parts = partsFor(timeZone || 'Africa/Lagos');
  } catch (error) {
    if (!(error instanceof RangeError)) throw error;
    // Preserve the application's documented default for missing/legacy zone data.
    parts = partsFor('Africa/Lagos');
  }
  const value = (kind: Intl.DateTimeFormatPartTypes) => parts.find(part => part.type === kind)!.value;
  return `${value('year')}-${value('month')}-${value('day')}`;
}
