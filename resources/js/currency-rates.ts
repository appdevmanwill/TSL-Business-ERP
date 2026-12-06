export type CurrencyConfiguration = {
  enabledCurrencies: string[];
  currencyRates: { currency: string; rate: string; effective_date: string }[];
};

/** One unit of foreign currency expressed in functional currency; dates are company calendar dates. */
export function configuredRate(
  configuration: CurrencyConfiguration | undefined,
  base: string,
  currency: string,
  date: string,
): string {
  if (currency === base) return "1.00000000";
  return (
    configuration?.currencyRates.find(
      (rate) =>
        rate.currency === currency && rate.effective_date.split("T")[0] <= date,
    )?.rate || ""
  );
}
