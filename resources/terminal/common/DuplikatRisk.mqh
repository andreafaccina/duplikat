#ifndef DUPLIKAT_RISK_MQH
#define DUPLIKAT_RISK_MQH

bool DuplikatRiskNumber(const double value)
{
   return MathIsValidNumber(value) && MathAbs(value) < 100000000000000.0;
}

string DuplikatRiskAccount()
{
#ifdef __MQL5__
   const double balance=AccountInfoDouble(ACCOUNT_BALANCE);
   const double equity=AccountInfoDouble(ACCOUNT_EQUITY);
   const double margin=AccountInfoDouble(ACCOUNT_MARGIN);
   const double freeMargin=AccountInfoDouble(ACCOUNT_MARGIN_FREE);
   const double pnl=AccountInfoDouble(ACCOUNT_PROFIT);
#else
   const double balance=AccountBalance();
   const double equity=AccountEquity();
   const double margin=AccountMargin();
   const double freeMargin=AccountFreeMargin();
   const double pnl=AccountProfit();
#endif
   if(!DuplikatRiskNumber(balance) || !DuplikatRiskNumber(equity) || !DuplikatRiskNumber(margin) ||
      !DuplikatRiskNumber(freeMargin) || !DuplikatRiskNumber(pnl) || margin<0)
      return "null";
   return "{\"balance\":"+BridgeJsonString(DoubleToString(balance,8))+
      ",\"equity\":"+BridgeJsonString(DoubleToString(equity,8))+
      ",\"margin_used\":"+BridgeJsonString(DoubleToString(margin,8))+
      ",\"free_margin\":"+BridgeJsonString(DoubleToString(freeMargin,8))+
      ",\"unrealized_pnl\":"+BridgeJsonString(DoubleToString(pnl,8))+"}";
}

string DuplikatRiskSymbol(const string symbol)
{
   MqlTick quote;
   if(!SymbolInfoTick(symbol,quote) || quote.time<=0 || TimeCurrent()-quote.time>20 || quote.time-TimeCurrent()>5 ||
      !DuplikatRiskNumber(quote.bid) || !DuplikatRiskNumber(quote.ask) || quote.bid<=0 || quote.ask<quote.bid)
      return "null";
   double tickSize=SymbolInfoDouble(symbol,SYMBOL_TRADE_TICK_SIZE);
   double tickLoss=0;
   if(!DuplikatRiskNumber(tickSize) || tickSize<=0)
      return "null";
#ifdef __MQL5__
   const long calculation=SymbolInfoInteger(symbol,SYMBOL_TRADE_CALC_MODE);
   if(calculation!=SYMBOL_CALC_MODE_FOREX && calculation!=SYMBOL_CALC_MODE_FOREX_NO_LEVERAGE &&
      calculation!=SYMBOL_CALC_MODE_CFD && calculation!=SYMBOL_CALC_MODE_CFDINDEX &&
      calculation!=SYMBOL_CALC_MODE_CFDLEVERAGE && calculation!=SYMBOL_CALC_MODE_FUTURES &&
      calculation!=SYMBOL_CALC_MODE_EXCH_FUTURES && calculation!=SYMBOL_CALC_MODE_EXCH_STOCKS)
      return "null";
   const double probeVolume=SymbolInfoDouble(symbol,SYMBOL_VOLUME_MIN);
   double buyLoss=0,sellLoss=0;
   if(!DuplikatRiskNumber(probeVolume) || probeVolume<=0 || quote.ask<=tickSize ||
      !OrderCalcProfit(ORDER_TYPE_BUY,symbol,probeVolume,quote.ask,quote.ask-tickSize,buyLoss) ||
      !OrderCalcProfit(ORDER_TYPE_SELL,symbol,probeVolume,quote.bid,quote.bid+tickSize,sellLoss) ||
      buyLoss>=0 || sellLoss>=0)
      return "null";
   tickLoss=MathMax(-buyLoss,-sellLoss)/probeVolume;
#else
   // MODE_TICKVALUE is documented in deposit currency; restrict MT4 to its Forex profit model.
   if((int)MarketInfo(symbol,MODE_PROFITCALCMODE)!=0)
      return "null";
   tickLoss=MarketInfo(symbol,MODE_TICKVALUE);
#endif
   if(!DuplikatRiskNumber(tickLoss) || tickLoss<=0 || StringToDouble(DoubleToString(tickLoss,10))<=0 ||
      StringToDouble(DoubleToString(tickSize,10))<=0)
      return "null";
   return "{\"tick_size\":"+BridgeJsonString(DoubleToString(tickSize,10))+
      ",\"tick_value_loss\":"+BridgeJsonString(DoubleToString(tickLoss,10))+
      ",\"currency\":"+BridgeJsonString(AccountInfoString(ACCOUNT_CURRENCY))+
      ",\"bid\":"+BridgeJsonString(DoubleToString(quote.bid,10))+
      ",\"ask\":"+BridgeJsonString(DoubleToString(quote.ask,10))+",\"linear\":true}";
}

#endif
